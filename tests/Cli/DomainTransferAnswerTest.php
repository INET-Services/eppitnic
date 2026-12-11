<?php

namespace Eppitnic\Tests\Cli;

use Eppitnic\Cli\Command\DomainTransferCommand;
use Eppitnic\Cli\UsageError;
use Eppitnic\Tests\Support\CommandCatalog;
use Eppitnic\Tests\Support\EppTestCase;
use Eppitnic\Tests\Support\FakeTransport;
use RedBeanPHP\R;

/**
 * `domain transfer approve|reject` answer a transfer-out: without an authinfo
 * the registry's own is read and sent, and the answer goes to the history.
 * A request still needs its authinfo.
 */
final class DomainTransferAnswerTest extends EppTestCase
{
    private FakeTransport $sent;

    protected function setUp(): void {
        parent::setUp();

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        foreach (['transfers', 'domains', 'users', 'history'] as $table) {
            R::exec("DROP TABLE IF EXISTS {$table}");
        }
        R::exec('CREATE TABLE users (id INTEGER PRIMARY KEY, reseller_id INTEGER)');
        R::exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, reseller_id INTEGER)');
        R::exec('CREATE TABLE transfers (id INTEGER PRIMARY KEY, reseller_id INTEGER, domain TEXT, status TEXT)');
        R::exec('CREATE TABLE history (id INTEGER PRIMARY KEY, timestamp TEXT DEFAULT CURRENT_TIMESTAMP,
                 user_id INTEGER, object TEXT, object_id INTEGER, action TEXT, network TEXT, data TEXT)');
        R::exec('INSERT INTO users (id, reseller_id) VALUES (5, 2)');
        R::exec("INSERT INTO domains (domain, reseller_id) VALUES ('example-one.it', 2)");
        R::exec("INSERT INTO transfers (reseller_id, domain, status) VALUES (2, 'example-one.it', 'pending')");
    }

    /** @param string[] $responses what the registry answers after login */
    private function answer(array $args, array $responses): int {
        $command = new DomainTransferCommand(['--yes', '--user=5', ...$args]);
        $command->useErrorStream(fopen('php://memory', 'w+'));

        $this->sent = new FakeTransport();
        $this->sent->queue(CommandCatalog::GREETING_RESPONSE);
        $this->sent->queue(CommandCatalog::OK_RESPONSE); // login()
        foreach ($responses as $response) {
            $this->sent->queue($response);
        }
        $this->sent->queue(CommandCatalog::OK_RESPONSE); // logout()
        $this->nic->setTransport($this->sent);
        $command->useClient($this->nic);

        ob_start();
        try {
            return $command->run();
        } finally {
            ob_end_clean();
        }
    }

    public static function answers(): array {
        return ['approve' => ['approve', 'approved'], 'reject' => ['reject', 'rejected']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testWithoutAnAuthinfoTheRegistrysOwnIsSentAndTheAnswerRecorded(string $operation, string $recorded): void {
        $status = $this->answer([$operation, 'example-one.it'], [CommandCatalog::DOMAIN_INFO_RESPONSE, CommandCatalog::OK_RESPONSE]);

        $this->assertSame(0, $status);
        $requests = implode('', $this->sent->requests);
        $this->assertStringContainsString('<domain:info', $requests);
        $this->assertStringContainsString("<transfer op=\"{$operation}\">", $requests);
        $this->assertStringContainsString('<domain:pw>AUTHINFO12345678</domain:pw>', $requests);
        $this->assertSame(0, (int) R::getCell('SELECT COUNT(*) FROM transfers'));

        $rows = R::getAll('SELECT user_id, object, object_id, action, data FROM history');
        $this->assertCount(1, $rows);
        $this->assertSame([5, 'domains', 1, 'update'], [(int) $rows[0]['user_id'], $rows[0]['object'], (int) $rows[0]['object_id'], $rows[0]['action']]);
        $this->assertSame(['domain' => 'example-one.it', 'transfer' => $recorded], json_decode($rows[0]['data'], true));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testAGivenAuthinfoIsSentWithoutReadingTheDomain(string $operation): void {
        $status = $this->answer(['--authinfo=GIVEN12345678901', $operation, 'example-one.it'], [CommandCatalog::OK_RESPONSE]);

        $this->assertSame(0, $status);
        $requests = implode('', $this->sent->requests);
        $this->assertStringContainsString('<domain:pw>GIVEN12345678901</domain:pw>', $requests);
        $this->assertStringNotContainsString('<domain:info', $requests);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testAFailedReadFailsTheDomainAndRecordsNothing(string $operation): void {
        $status = $this->answer([$operation, 'example-one.it'], [CommandCatalog::loginRefusal('2303', 'Object does not exist', '', 'gone')]);

        $this->assertSame(DOMAIN_TRANSFER_FAILED, $status);
        $this->assertStringNotContainsString('<transfer', implode('', $this->sent->requests));
        $this->assertSame(1, (int) R::getCell('SELECT COUNT(*) FROM transfers'));
        $this->assertSame(0, (int) R::getCell('SELECT COUNT(*) FROM history'));
    }

    public function testARequestWithoutAnAuthinfoIsRefusedBeforeTheRegistryIsAsked(): void {
        try {
            $this->answer(['request', 'example-one.it'], []);
            $this->fail('expected a UsageError');
        } catch (UsageError $e) {
            $this->assertStringContainsString('no authinfo', $e->getMessage());
            $this->assertSame([], $this->sent->requests);
        }
    }
}
