<?php

namespace Eppitnic\Tests\Cli;

use Eppitnic\Cli\Command\PollProcessCommand;
use Eppitnic\Cli\SessionError;
use Eppitnic\Cli\UsageError;
use Eppitnic\Config;
use Eppitnic\Service\Notifier;
use Eppitnic\Tests\Support\CommandCatalog;
use Eppitnic\Tests\Support\EppTestCase;
use Eppitnic\Tests\Support\FakeMailer;
use Eppitnic\Tests\Support\FakeTransport;
use RedBeanPHP\R;

/**
 * `poll process`'s own `poll_process.enabled` guard -- the actual
 * drain/reconcile/rotate behaviour when enabled is exercised through
 * PollProcessor/RegistryPasswordChange's own tests, not duplicated here.
 * The notify-on-drain glue (watermark a message id, notify only what is
 * newer) is covered below against an empty queue -- Notifier's own
 * filtering/routing is NotifierTest's job, not re-tested here.
 */
final class PollProcessCommandTest extends EppTestCase
{
    protected function setUp(): void {
        parent::setUp();

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        foreach (['settings', 'messages'] as $table) {
            R::exec("DROP TABLE IF EXISTS {$table}");
        }
        R::exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
        R::exec('CREATE TABLE messages (id INTEGER PRIMARY KEY, cl_trid TEXT, sv_trid TEXT, type TEXT,
                 domain TEXT, ac_id TEXT, re_id TEXT, data TEXT, archived_time TEXT, archived_user_id INTEGER,
                 created_time TEXT DEFAULT CURRENT_TIMESTAMP)');

        Config::loadForTesting(static::SETTINGS + [
            'poll_process' => ['enabled' => false, 'frequency_minutes' => 5, 'last_run_at' => null],
            'smtp' => [
                'enabled' => false, 'host' => 'localhost', 'port' => null, 'sender' => '',
                'recipient_mode' => 'system', 'recipient' => '', 'username' => '', 'password' => '',
                'auth_type' => 'plain', 'message_types' => [], 'fulltext' => '',
            ],
        ]);

        FakeMailer::reset();
        Notifier::useMailerFactory(fn() => new FakeMailer(true));
    }

    protected function tearDown(): void {
        Notifier::useMailerFactory(null);
        parent::tearDown();
    }

    private function capture(callable $fn): string {
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    /** An empty registry queue: hello, login, one poll req with no msgQ, logout. */
    private function runAgainstAnEmptyQueue(array $args = []): string {
        $command = new PollProcessCommand($args);
        $command->useErrorStream(fopen('php://memory', 'w+'));

        $transport = new FakeTransport();
        $transport->queue(CommandCatalog::GREETING_RESPONSE);
        $transport->queue(CommandCatalog::OK_RESPONSE); // login
        $transport->queue(CommandCatalog::OK_RESPONSE); // poll req -- no msgQ, count() reads as 0
        $transport->queue(CommandCatalog::OK_RESPONSE); // logout
        $this->nic->setTransport($transport);
        $command->useClient($this->nic);

        return $this->capture(fn() => $this->assertSame(0, $command->run()));
    }

    public function testDisabledIsANoOpAndNeverTouchesTheRegistry(): void {
        $command = new PollProcessCommand([]);
        $command->useErrorStream(fopen('php://memory', 'w+'));

        $output = $this->capture(fn() => $this->assertSame(0, $command->run()));

        $this->assertStringContainsString('poll process is off', $output);
        $this->assertStringContainsString('config poll-process-set enabled true', $output);
    }

    /**
     * The enabled check comes before the --dry-run rejection: a disabled job
     * reports itself off rather than throwing over a flag that would not
     * have mattered anyway.
     */
    public function testDisabledShortCircuitsBeforeTheDryRunRejection(): void {
        $command = new PollProcessCommand(['--dry-run']);
        $command->useErrorStream(fopen('php://memory', 'w+'));

        $output = $this->capture(fn() => $this->assertSame(0, $command->run()));

        $this->assertStringContainsString('poll process is off', $output);
    }

    public function testEnabledRejectsDryRun(): void {
        Config::loadForTesting(static::SETTINGS + [
            'poll_process' => ['enabled' => true, 'frequency_minutes' => 5, 'last_run_at' => null],
        ]);

        $this->expectException(UsageError::class);
        (new PollProcessCommand(['--dry-run']))->run();
    }

    public function testAnEmptyQueueNotifiesNothing(): void {
        Config::loadForTesting(static::SETTINGS + [
            'poll_process' => ['enabled' => true, 'frequency_minutes' => 5, 'last_run_at' => null],
            'smtp' => [
                'enabled' => true, 'host' => 'localhost', 'port' => null, 'sender' => 'eppitnic@example.it',
                'recipient_mode' => 'system', 'recipient' => 'admin@example.it', 'username' => '', 'password' => '',
                'auth_type' => 'plain', 'message_types' => [], 'fulltext' => '',
            ],
        ]);

        $this->runAgainstAnEmptyQueue();

        $this->assertSame([], FakeMailer::$sent);
    }

    /**
     * The watermark (max messages.id before this run) is the boundary --
     * anything already there when the run starts must never be re-notified,
     * regardless of how the id compares to whatever the registry drains.
     * Not a passwdReminder: that would start a real rotation over the network.
     */
    public function testAPreExistingMessageIsNeverReNotified(): void {
        R::exec("INSERT INTO messages (type, domain, data) VALUES ('creditMsgData', NULL, 'an old balance')");

        Config::loadForTesting(static::SETTINGS + [
            'poll_process' => ['enabled' => true, 'frequency_minutes' => 5, 'last_run_at' => null],
            'smtp' => [
                'enabled' => true, 'host' => 'localhost', 'port' => null, 'sender' => 'eppitnic@example.it',
                'recipient_mode' => 'system', 'recipient' => 'admin@example.it', 'username' => '', 'password' => '',
                'auth_type' => 'plain', 'message_types' => [], 'fulltext' => '',
            ],
        ]);

        $this->runAgainstAnEmptyQueue();

        $this->assertSame([], FakeMailer::$sent, 'a message from before this run must not be re-notified');
    }

    private function enable(): void {
        Config::loadForTesting(static::SETTINGS + [
            'poll_process' => ['enabled' => true, 'frequency_minutes' => 5, 'last_run_at' => null],
        ]);
    }

    private function insertMessage(int $daysOld): int {
        $created = gmdate('Y-m-d H:i:s', strtotime(R::getCell('SELECT CURRENT_TIMESTAMP') . ' UTC') - $daysOld * 86400);
        R::exec("INSERT INTO messages (type, domain, data, created_time) VALUES ('x', 'a.it', '', ?)", [$created]);
        return (int) R::getInsertID();
    }

    public function testAMessageLeftForMoreThanAYearIsArchivedAndReported(): void {
        $this->enable();
        $old = $this->insertMessage(366);
        $young = $this->insertMessage(364);

        $output = $this->runAgainstAnEmptyQueue();

        $this->assertStringContainsString('archived 1 message(s) left unarchived for more than 365 days', $output);
        $this->assertNotNull(R::getCell('SELECT archived_time FROM messages WHERE id = ?', [$old]));
        $this->assertNull(R::getCell('SELECT archived_time FROM messages WHERE id = ?', [$young]));
    }

    public function testNothingToArchiveIsNotReported(): void {
        $this->enable();
        $this->insertMessage(364);

        $output = $this->runAgainstAnEmptyQueue();

        $this->assertStringNotContainsString('left unarchived', $output);
    }

    public function testTheArchivingHappensWithTheRegistryUnreachable(): void {
        $this->enable();
        $old = $this->insertMessage(400);

        $command = new PollProcessCommand([]);
        $command->useErrorStream(fopen('php://memory', 'w+'));
        $this->nic->setTransport(new FakeTransport()); // nothing queued: no session
        $command->useClient($this->nic);

        ob_start();
        try {
            $command->run();
            $this->fail('the registry was expected to be unreachable');
        } catch (SessionError) {
        } finally {
            ob_end_clean();
        }

        $this->assertNotNull(R::getCell('SELECT archived_time FROM messages WHERE id = ?', [$old]));
    }

    public function testDisabledArchivesNothing(): void {
        $old = $this->insertMessage(400);

        $this->capture(fn() => (new PollProcessCommand([]))->run());

        $this->assertNull(R::getCell('SELECT archived_time FROM messages WHERE id = ?', [$old]));
    }
}
