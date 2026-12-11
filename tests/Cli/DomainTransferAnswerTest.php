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
 * An approved domain is deactivated locally. A request still needs its
 * authinfo.
 */
final class DomainTransferAnswerTest extends EppTestCase
{
    private FakeTransport $sent;

    /** @var resource what the last command wrote to stderr */
    private $errors;

    protected function setUp(): void {
        parent::setUp();

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        foreach (['transfers', 'domains', 'users', 'history', 'tasks', 'settings'] as $table) {
            R::exec("DROP TABLE IF EXISTS {$table}");
        }
        R::exec('CREATE TABLE users (id INTEGER PRIMARY KEY, reseller_id INTEGER)');
        R::exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, reseller_id INTEGER, active INTEGER DEFAULT 1, ns TEXT)');
        R::exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, value TEXT)');
        R::exec('CREATE TABLE tasks (id INTEGER PRIMARY KEY, domain TEXT, date TEXT, notice TEXT, object TEXT,
                 action TEXT, active INTEGER DEFAULT 1, exit_code INTEGER, exit_message TEXT)');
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
        $this->errors = fopen('php://memory', 'w+');
        $command->useErrorStream($this->errors);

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

        $rows = R::getAll("SELECT user_id, object, object_id, action, data FROM history WHERE action = 'update'");
        $this->assertCount(1, $rows);
        $this->assertSame([5, 'domains', 1, 'update'], [(int) $rows[0]['user_id'], $rows[0]['object'], (int) $rows[0]['object_id'], $rows[0]['action']]);
        $this->assertSame(['domain' => 'example-one.it', 'transfer' => $recorded], json_decode($rows[0]['data'], true));
    }

    public function testApprovingDeactivatesTheDomainAndCancelsAScheduledDeletion(): void {
        R::exec("INSERT INTO tasks (domain, date, notice, object, action) VALUES ('example-one.it', '2027-05-01', 'scheduled deletion', 'registry', 'delete')");
        $task = (int) R::getInsertID();

        $status = $this->answer(['--authinfo=GIVEN12345678901', 'approve', 'example-one.it'], [CommandCatalog::OK_RESPONSE]);

        $this->assertSame(0, $status);
        $this->assertSame(0, (int) R::getCell("SELECT active FROM domains WHERE domain = 'example-one.it'"));
        $this->assertSame(0, (int) R::getCell('SELECT active FROM tasks WHERE id = ?', [$task]));
        $row = R::getRow("SELECT user_id, data FROM history WHERE object = 'domains' AND action = 'delete'");
        $this->assertSame(5, (int) $row['user_id']);
        $this->assertSame($task, json_decode($row['data'], true)['task_id']);
    }

    public function testRejectingLeavesTheDomainActive(): void {
        $status = $this->answer(['--authinfo=GIVEN12345678901', 'reject', 'example-one.it'], [CommandCatalog::OK_RESPONSE]);

        $this->assertSame(0, $status);
        $this->assertSame(1, (int) R::getCell("SELECT active FROM domains WHERE domain = 'example-one.it'"));
    }

    public function testADryRunApprovalDeactivatesNothing(): void {
        $this->answer(['--dry-run', '--authinfo=GIVEN12345678901', 'approve', 'example-one.it'], [CommandCatalog::OK_RESPONSE]);

        $this->assertSame(1, (int) R::getCell("SELECT active FROM domains WHERE domain = 'example-one.it'"));
    }

    public function testAFailedLocalDeactivationIsAWarningNotAFailure(): void {
        R::exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON domains BEGIN SELECT RAISE(ABORT, 'read-only'); END");

        $status = $this->answer(['--authinfo=GIVEN12345678901', 'approve', 'example-one.it'], [CommandCatalog::OK_RESPONSE]);

        $this->assertSame(0, $status);
        rewind($this->errors);
        $this->assertStringContainsString('example-one.it: approved at the registry, but not deactivated locally', stream_get_contents($this->errors));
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
