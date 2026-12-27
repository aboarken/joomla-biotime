<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Audit\AuditLogInterface;
use BiotimePortal\Component\Biotime\Administrator\Audit\DbAuditLog;
use BiotimePortal\Component\Biotime\Tests\Support\ArrayLogger;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseFactory;
use PHPUnit\Framework\TestCase;

/**
 * The audit table #__biotime_audit, against a real database (SQLite in memory).
 */
final class DbAuditLogTest extends TestCase
{
    private DatabaseDriver $db;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not available');
        }

        $this->db = (new DatabaseFactory())->getDriver('sqlite', ['database' => ':memory:', 'prefix' => 'j_']);
        $this->db->setQuery('CREATE TABLE "j_biotime_audit" ("id" integer PRIMARY KEY AUTOINCREMENT, "user_id" integer NOT NULL DEFAULT 0, "actor_id" integer NOT NULL DEFAULT 0, "action" varchar(50) NOT NULL, "result" varchar(20) NOT NULL, "detail" varchar(255) NOT NULL DEFAULT \'\', "created" datetime NOT NULL)')->execute();
    }

    /**
     * 1.3.53: prune() passed an expression to bind(), which takes a reference: PHP raised
     * "Only variables should be passed by reference" on the daily clean-up.
     */
    public function testOldEntriesAreDeletedWithoutAPhpNotice(): void
    {
        $log   = new ArrayLogger();
        $audit = new DbAuditLog($this->db, $log);
        $audit->record(5, 'leave.request', AuditLogInterface::RESULT_OK, 'new');
        $this->db->setQuery('INSERT INTO "j_biotime_audit" ("user_id", "action", "result", "created") VALUES (5, \'leave.request\', \'ok\', \'2020-01-01 00:00:00\')')->execute();

        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        });

        try {
            $deleted = $audit->prune(new \DateTimeImmutable('-365 days', new \DateTimeZone('UTC')));
        } finally {
            restore_error_handler();
        }

        self::assertSame(1, $deleted);
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM "j_biotime_audit"')->loadResult(), 'the recent entry stays');
        self::assertSame([], $log->records);
    }
}
