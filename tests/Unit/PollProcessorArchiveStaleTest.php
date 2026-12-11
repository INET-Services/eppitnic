<?php

namespace Eppitnic\Tests\Unit;

use Eppitnic\Service\PollProcessor;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

/**
 * archiveStale() archives what stayed unarchived for more than a year, with
 * no user behind it; a younger message and an archived one are not touched.
 */
final class PollProcessorArchiveStaleTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        R::exec('DROP TABLE IF EXISTS messages');
        R::exec('CREATE TABLE messages (id INTEGER PRIMARY KEY, type TEXT, domain TEXT, data TEXT,
                 archived_time TEXT, archived_user_id INTEGER, created_time TEXT DEFAULT CURRENT_TIMESTAMP)');
    }

    private function insert(int $daysOld, ?string $archivedTime = null): int {
        $created = gmdate('Y-m-d H:i:s', strtotime(R::getCell('SELECT CURRENT_TIMESTAMP') . ' UTC') - $daysOld * 86400);
        R::exec(
            "INSERT INTO messages (type, domain, data, created_time, archived_time) VALUES ('x', 'a.it', '', ?, ?)",
            [$created, $archivedTime]
        );
        return (int) R::getInsertID();
    }

    private function archivedTime(int $id): ?string {
        return R::getCell('SELECT archived_time FROM messages WHERE id = ?', [$id]);
    }

    public function testArchivesAMessageOlderThanAYearWithoutAUser(): void {
        $old = $this->insert(366);

        $this->assertSame(1, PollProcessor::archiveStale());

        $this->assertNotNull($this->archivedTime($old));
        $this->assertNull(R::getCell('SELECT archived_user_id FROM messages WHERE id = ?', [$old]));
    }

    public function testLeavesAYoungerMessageUnarchived(): void {
        $young = $this->insert(364);

        $this->assertSame(0, PollProcessor::archiveStale());

        $this->assertNull($this->archivedTime($young));
    }

    public function testLeavesAnArchivedMessageItsStamp(): void {
        $archived = $this->insert(800, '2026-01-02 03:04:05');

        $this->assertSame(0, PollProcessor::archiveStale());

        $this->assertSame('2026-01-02 03:04:05', $this->archivedTime($archived));
    }

    public function testCountsOnlyWhatItArchived(): void {
        $this->insert(366);
        $this->insert(1000);
        $this->insert(364);
        $this->insert(1000, '2026-01-02 03:04:05');

        $this->assertSame(2, PollProcessor::archiveStale());
        $this->assertSame(0, PollProcessor::archiveStale());
        $this->assertSame(3, (int) R::getCell('SELECT COUNT(*) FROM messages WHERE archived_time IS NOT NULL'));
    }
}
