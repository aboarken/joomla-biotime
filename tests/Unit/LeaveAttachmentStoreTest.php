<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachmentStore;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseFactory;
use PHPUnit\Framework\TestCase;

/**
 * #__biotime_leave_attachments (1.3.26): the portal keeps which request each Request Leave PDF
 * belongs to, against a real database (SQLite in memory, Joomla's database driver API).
 */
final class LeaveAttachmentStoreTest extends TestCase
{
    private DatabaseDriver $db;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not available');
        }

        $this->db = (new DatabaseFactory())->getDriver('sqlite', ['database' => ':memory:', 'prefix' => 'j_']);
        $this->db->setQuery('CREATE TABLE "j_biotime_leave_attachments" ("request_id" bigint NOT NULL PRIMARY KEY, "file" varchar(100) NOT NULL,
            "employee_id" bigint NOT NULL DEFAULT 0, "created" datetime NOT NULL)')->execute();
    }

    public function testAFileIsKeptForItsRequestAndAddedToTheLists(): void
    {
        $store = new LeaveAttachmentStore($this->db);
        $store->add(1001, 'portal/ahmad-moussa-leave-08-12-2026-13-50-22.pdf', 2);
        $store->add(1002, '../../etc/passwd', 2);
        $store->add(1003, 'att/leave/scan.jpg', 2);
        $store->add(0, 'portal/x.pdf', 2);

        self::assertSame('ahmad-moussa-leave-08-12-2026-13-50-22.pdf', $store->get(1001));
        self::assertNull($store->get(1002), 'never a path of its own');
        self::assertNull($store->get(1003), 'only the portal\'s PDFs');
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM "j_biotime_leave_attachments"')->loadResult());
        self::assertSame([1001 => 'ahmad-moussa-leave-08-12-2026-13-50-22.pdf'], $store->forRequests([1001, 1002, 7, 1001]));
        self::assertSame([], $store->forRequests([]));

        $rows = $store->addTo([
            ['id' => 1001, 'attachment' => null, 'portal_file' => false],
            ['id' => 500, 'attachment' => 'ticket.pdf', 'portal_file' => false],
        ]);

        self::assertSame(['id' => 1001, 'attachment' => 'ahmad-moussa-leave-08-12-2026-13-50-22.pdf', 'portal_file' => true], $rows[0]);
        self::assertSame(['id' => 500, 'attachment' => 'ticket.pdf', 'portal_file' => false], $rows[1], 'ZKBioTime\'s own attachment is left as it is');
    }
}
