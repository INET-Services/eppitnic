<?php

namespace Eppitnic\Tests\Cli;

use Eppitnic\Cli\Command\DomainUpdateCommand;
use Eppitnic\Cli\UsageError;
use Eppitnic\Config;
use Eppitnic\Epp\Client;
use Eppitnic\Persistence\SerializedColumn;
use Eppitnic\Tests\Support\CommandCatalog;
use Eppitnic\Tests\Support\EppTestCase;
use Eppitnic\Tests\Support\FakeTransport;
use RedBeanPHP\R;

/** --add-ds and --rem-ds on `domain update`: the request sent and what is stored. */
final class DomainUpdateDsCommandTest extends EppTestCase
{
    private const OLD_A = 'AAAA0000AAAA0000AAAA0000AAAA0000AAAA0000';
    private const OLD_B = 'BBBB0000BBBB0000BBBB0000BBBB0000BBBB0000';
    private const NEW_A = 'CCCC0000CCCC0000CCCC0000CCCC0000CCCC0000';

    private string $errors = '';
    private int $exit = 0;

    protected function setUp(): void {
        parent::setUp();

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        foreach (['domains', 'history'] as $table) {
            R::exec("DROP TABLE IF EXISTS {$table}");
        }
        R::exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, reseller_id INTEGER, active INTEGER DEFAULT 1,
                 status TEXT, authinfo TEXT, ns TEXT, registrant TEXT, admin TEXT, tech TEXT,
                 cr_date TEXT, ex_date TEXT, dnssec TEXT, last_invoice TEXT)');
        R::exec('CREATE TABLE history (id INTEGER PRIMARY KEY, timestamp TEXT DEFAULT CURRENT_TIMESTAMP,
                 user_id INTEGER, object TEXT, object_id INTEGER, action TEXT, network TEXT, data TEXT)');
        R::exec("INSERT INTO domains (domain, reseller_id, registrant) VALUES ('example-one.it', 2, 'REGI1234REGI5678')");
    }

    /**
     * Run `domain update` against a registry that holds $held for the domain.
     *
     * @param array<string, int> $held digest => keytag
     * @return string[] the update requests sent
     */
    private function update(array $argv, array $held = []): array {
        $transport = new FakeTransport();
        $transport->queue(CommandCatalog::GREETING_RESPONSE);
        $transport->queue(CommandCatalog::OK_RESPONSE);
        $transport->queue(CommandCatalog::domainInfoWithDs($held));
        $transport->queue(CommandCatalog::OK_RESPONSE);
        $transport->queue(CommandCatalog::OK_RESPONSE);
        $this->nic->setTransport($transport);

        $stream = fopen('php://memory', 'w+');
        $command = new DomainUpdateCommand(array_merge(['--yes'], $argv, ['example-one.it']));
        $command->useClient($this->nic);
        $command->useErrorStream($stream);
        ob_start();
        try {
            $this->exit = $command->run();
        } finally {
            ob_end_clean();
        }
        rewind($stream);
        $this->errors = (string) stream_get_contents($stream);

        return array_values(array_filter($transport->requests, fn($r) => str_contains($r, '<domain:update')));
    }

    /** @return array<string, array> the stored DS records, by digest */
    private function stored(): array {
        return SerializedColumn::toArray((string) R::getCell("SELECT dnssec FROM domains WHERE domain = 'example-one.it'"));
    }

    public function testAddDsSendsTheRecordAndStoresIt(): void {
        $updates = $this->update(['--add-ds=12345:13:2:' . self::NEW_A]);

        $this->assertCount(1, $updates);
        $this->assertStringContainsString('<secDNS:add>', $updates[0]);
        $this->assertStringContainsString('<secDNS:keyTag>12345</secDNS:keyTag>', $updates[0]);
        $this->assertStringContainsString('<secDNS:alg>13</secDNS:alg>', $updates[0]);
        $this->assertStringContainsString('<secDNS:digestType>2</secDNS:digestType>', $updates[0]);
        $this->assertStringContainsString('<secDNS:digest>' . self::NEW_A . '</secDNS:digest>', $updates[0]);
        $this->assertStringNotContainsString('<secDNS:rem>', $updates[0]);
        $this->assertEquals(
            [self::NEW_A => ['keytag' => '12345', 'algorithm' => '13', 'digesttype' => '2']],
            $this->stored()
        );
        $this->assertSame(0, $this->exit);
    }

    public function testRemDsMatchesTheHeldDigestInAnyCase(): void {
        $updates = $this->update(['--rem-ds=' . strtolower(self::OLD_A)], [self::OLD_A => 11]);

        $this->assertCount(1, $updates);
        $this->assertStringContainsString('<secDNS:rem>', $updates[0]);
        $this->assertStringContainsString('<secDNS:digest>' . self::OLD_A . '</secDNS:digest>', $updates[0]);
        $this->assertStringNotContainsString('<secDNS:add>', $updates[0]);
        $this->assertSame([], $this->stored());
    }

    public function testARolloverRemovesTheOldRecordAndAddsTheNewInOneUpdate(): void {
        $updates = $this->update(
            ['--rem-ds=' . self::OLD_A, '--add-ds=21:13:2:' . self::NEW_A],
            [self::OLD_A => 11, self::OLD_B => 12]
        );

        $this->assertCount(1, $updates);
        $this->assertLessThan(strpos($updates[0], '<secDNS:add>'), strpos($updates[0], '<secDNS:rem>'));
        $this->assertStringContainsString('<secDNS:digest>' . self::OLD_A . '</secDNS:digest>', $updates[0]);
        $this->assertStringContainsString('<secDNS:digest>' . self::NEW_A . '</secDNS:digest>', $updates[0]);
        $this->assertStringNotContainsString(self::OLD_B, $updates[0]);
        $this->assertSame([self::OLD_B, self::NEW_A], array_map('strval', array_keys($this->stored())));
        $this->assertSame(0, $this->exit);
    }

    public function testRemDsOfAnUnsetDigestWarnsAndSendsNothing(): void {
        $updates = $this->update(['--rem-ds=' . self::NEW_A], [self::OLD_A => 11]);

        $this->assertSame([], $updates);
        $this->assertStringContainsString('example-one.it: DS ' . self::NEW_A . ' is not set', $this->errors);
        $this->assertSame(0, $this->exit);
    }

    public function testAnIdenticalAddDsIsSkippedSilently(): void {
        $updates = $this->update(['--add-ds=11:13:2:' . strtolower(self::OLD_A)], [self::OLD_A => 11]);

        $this->assertSame([], $updates);
        $this->assertSame('', $this->errors);
        $this->assertSame(0, $this->exit);
    }

    public function testAddDsWithNewValuesForAHeldDigestReplacesIt(): void {
        $updates = $this->update(['--add-ds=99:13:2:' . strtolower(self::OLD_A)], [self::OLD_A => 11]);

        $this->assertCount(1, $updates);
        $this->assertStringContainsString('<secDNS:keyTag>11</secDNS:keyTag>', $updates[0]);
        $this->assertStringContainsString('<secDNS:keyTag>99</secDNS:keyTag>', $updates[0]);
        $this->assertLessThan(strpos($updates[0], '<secDNS:add>'), strpos($updates[0], '<secDNS:rem>'));
        $this->assertSame('99', (string) $this->stored()[self::OLD_A]['keytag']);
    }

    public function testAThirdRecordIsRefusedByTheDomain(): void {
        $updates = $this->update(['--add-ds=21:13:2:' . self::NEW_A], [self::OLD_A => 11, self::OLD_B => 12]);

        $this->assertSame([], $updates);
        $this->assertStringContainsString('Only two DNSSEC sets', $this->errors);
        $this->assertNotSame(0, $this->exit);
    }

    public function testTheDomainFailsWhileDnssecIsOff(): void {
        Config::loadForTesting(['dnssec' => ['active' => 0]] + static::SETTINGS);
        $this->nic = new Client();

        $updates = $this->update(['--add-ds=12345:13:2:' . self::NEW_A]);

        $this->assertSame([], $updates);
        $this->assertStringContainsString('DNSSEC is switched off', $this->errors);
        $this->assertNotSame(0, $this->exit);
        $this->assertSame([], $this->stored());
    }

    public function testAMalformedAddDsIsAUsageError(): void {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('--add-ds: ');
        (new DomainUpdateCommand(['--dry-run', '--add-ds=12345:13:2', 'example-one.it']))->run();
    }
}
