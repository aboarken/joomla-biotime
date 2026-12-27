<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Database\DbConfig;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConnector;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Tests\Support\CatalogueQuery;
use PHPUnit\Framework\TestCase;

/**
 * My Leaves and My Approvals (1.1.0): leave requests and their stages, read only.
 */
final class LeaveReaderTest extends TestCase
{
    private function real(): LeaveReader
    {
        $env = getenv('BIOTIME_TEST_PG');

        if (!\is_string($env) || $env === '' || !\extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('BIOTIME_TEST_PG not set');
        }

        [$host, $port, $db, $user, $password] = explode(':', $env, 5);
        $config = new DbConfig('pgsql', $host, (int) $port, $db, $user, $password, DbConfig::SSL_REQUIRE);

        return new LeaveReader(static fn () => (new DbConnector())->connect($config), 'Asia/Riyadh');
    }

    /** Against the PostgreSQL fixture (tests/Support/sql/zkbiotime-pgsql.sql), when BIOTIME_TEST_PG is set. */
    public function testMyLeavesAreTheEmployeesOwnWithTheirStages(): void
    {
        $bob = $this->real()->requestsOf(2);

        self::assertSame([500, 503, 504, 501, 505], array_column($bob, 'id'), 'newest first, only Bob\'s');
        self::assertSame(['Annual Leave', 'Annual Leave', 'Annual Leave', 'Sick Leave', 'Sick Leave'], array_column($bob, 'leave'));

        $first = $bob[0];
        self::assertSame(['2026-11-24 08:00', '2026-11-24 16:00', '2026-11-10 09:30'], [$first['from'], $first['to'], $first['applied']], 'in the ZKBioTime server time zone');
        self::assertSame('Family event', $first['reason'], 'no markup');
        self::assertSame('ticket.pdf', $first['attachment'], 'the file name only');
        self::assertSame(1.0, $first['days']);
        self::assertSame(LeaveReader::PENDING, $first['status']);
        self::assertSame([['Head of Department', 1, LeaveReader::PENDING, true], ['HR', 2, LeaveReader::PENDING, false]], array_map(static fn (array $s): array => [$s['name'], $s['order'], $s['status'], $s['current']], $first['stages']));

        $approved = $bob[3];
        self::assertSame(LeaveReader::APPROVED, $approved['status'], 'stored as 2 on a real server (1.1.1)');
        self::assertSame(['Alice A', 'Alice A'], array_column($approved['stages'], 'approver'));
        self::assertSame('Get well', $approved['stages'][0]['remark']);

        // Approved as a whole while its stage row is still active, without a time (as found on a
        // real server, stage status 7): no stage is shown as the current one, and that stage is
        // shown as not decided.
        self::assertSame(LeaveReader::APPROVED, $bob[4]['status']);
        self::assertSame([[LeaveReader::NOT_DECIDED, false]], array_map(static fn (array $s): array => [$s['status'], $s['current']], $bob[4]['stages']));

        // 1.3.20: the punches of the leave's days, local time, in order; a double press once; not
        // the evening before nor the day after. 1.3.27: each with its device.
        self::assertSame([
            ['date' => '2026-11-24', 'time' => '07:25', 'device' => 'Main Gate'],
            ['date' => '2026-11-24', 'time' => '10:05', 'device' => 'Main Gate'],
            ['date' => '2026-11-24', 'time' => '12:40', 'device' => 'Main Gate'],
            ['date' => '2026-11-24', 'time' => '15:30', 'device' => 'Main Gate'],
        ], $first['punches']);
        self::assertSame([], $approved['punches'], 'no punches on those days');

        self::assertSame([502], array_column($this->real()->requestsOf(1), 'id'), 'Alice\'s own');
        self::assertSame([], $this->real()->requestsOf(999));
    }

    public function testMyApprovalsAreTheRequestsAtTheEmployeesStage(): void
    {
        $waiting = $this->real()->waitingFor(1);

        // 500: stage 1 lists Alice's role; 503: stage 2 was sent to Alice; 502 is her own; 501 and
        // 504 are decided; 505 is approved although its stage row is still active.
        self::assertSame([503, 500], array_column($waiting, 'id'), 'the longest waiting first');
        // 1.3.21: the Approval ID is the stage waiting for Alice (503: stage 2 = row 7; 500: row 1).
        self::assertSame([7, 1], array_column($waiting, 'approval_id'));
        self::assertSame(['Bob B', 'E2', 'Human Resources'], [$waiting[0]['employee'], $waiting[0]['emp_code'], $waiting[0]['department']]);
        self::assertSame([], $this->real()->waitingFor(2), 'Bob approves nothing');

        $decided = $this->real()->decidedBy(1);
        self::assertSame([6, 8, 4, 3], array_column($decided, 'approval_id'), 'the stage Alice decided');
        self::assertSame([[503, 'Head of Department', 2], [504, 'Head of Department', 3], [501, 'HR', 2], [501, 'Head of Department', 2]], array_map(static fn (array $r): array => [$r['id'], $r['decision']['stage'], $r['decision']['status']], $decided));
        self::assertSame('No cover', $decided[1]['decision']['remark']);
    }

    /** 1.3.21: the portal's attachment, only for the employee who sent the request and its approvers. */
    public function testAnAttachmentIsOnlyForTheEmployeeAndTheApprovers(): void
    {
        $reader = $this->real();

        self::assertSame('trip-booking.pdf', $reader->attachmentFor(503, 2), 'Bob\'s own request');
        self::assertSame('trip-booking.pdf', $reader->attachmentFor(503, 1), 'Alice: a stage sent to her');
        self::assertSame('doctor-note.pdf', $reader->attachmentFor(502, 1), 'Alice\'s own request');
        self::assertNull($reader->attachmentFor(502, 2), 'Bob neither sent nor approves it');
        self::assertNull($reader->attachmentFor(500, 2), 'ZKBioTime keeps its own files');
        self::assertNull($reader->attachmentFor(501, 2), 'no attachment');
        self::assertNull($reader->attachmentFor(9999, 2));
        // 1.3.26: the file the portal kept for the request, for the same people only.
        self::assertSame('kept-08-12-2026-13-50-22.pdf', $reader->attachmentFor(500, 2, 'portal/kept-08-12-2026-13-50-22.pdf'));
        self::assertSame('kept-08-12-2026-13-50-22.pdf', $reader->attachmentFor(501, 2, 'portal/kept-08-12-2026-13-50-22.pdf'));
        self::assertNull($reader->attachmentFor(502, 2, 'portal/kept-08-12-2026-13-50-22.pdf'), 'still not Bob\'s to open');
        self::assertSame('trip-booking.pdf', $reader->attachmentFor(503, 2, '../x.pdf'), 'never a path of its own');
        // 1.3.53: the bare name, as LeaveAttachmentStore::get() gives it (the link answered 404).
        self::assertSame('kept-08-12-2026-13-50-22.pdf', $reader->attachmentFor(501, 2, 'kept-08-12-2026-13-50-22.pdf'));
        self::assertSame('trip-booking.pdf', $reader->attachmentFor(503, 2, 'portal/../x.pdf'), 'never a path of its own');
        // 1.3.53: 505 was approved as a whole while its stage row stayed active: its stage's role
        // holder (Alice) no longer opens its file; Bob, who sent it, does.
        self::assertNull($reader->attachmentFor(505, 1, 'kept.pdf'), 'a finished request is not waiting at a stage');
        self::assertSame('kept.pdf', $reader->attachmentFor(505, 2, 'kept.pdf'));

        $bob = array_column($reader->requestsOf(2), null, 'id');
        self::assertSame(['trip-booking.pdf', true], [$bob[503]['attachment'], $bob[503]['portal_file']]);
        self::assertSame(['ticket.pdf', false], [$bob[500]['attachment'], $bob[500]['portal_file']]);
    }

    /** 1.3.36: the Leaves Dashboard reads every employee's requests touching the days chosen. */
    public function testTheLeavesDashboardListsEveryonesRequestsForTheDaysAndTypes(): void
    {
        $reader = $this->real();

        // November: Bob's and nobody else's (Alice's is 1 December), newest leave first.
        self::assertSame([505, 500, 504, 501], array_column($reader->allRequests([], '2026-11-01', '2026-11-30'), 'id'));
        self::assertSame([505, 501], array_column($reader->allRequests([31], '2026-11-01', '2026-11-30'), 'id'), 'Sick Leave only');
        self::assertSame([503, 502], array_column($reader->allRequests([30], '2026-12-01', '2026-12-31'), 'id'), 'Alice\'s too');
        // A leave touching the first or the last day counts (500 is on 24 November, Riyadh time).
        self::assertSame([500], array_column($reader->allRequests([], '2026-11-24', '2026-11-24'), 'id'));
        self::assertSame([], $reader->allRequests([], '2026-10-01', '2026-10-31'));

        $first = $reader->allRequests([], '2026-11-24', '2026-11-24')[0];
        self::assertSame('Bob B', $first['employee']);
        self::assertNotEmpty($first['stages'], 'with its stages');
        self::assertCount(4, $first['punches'], 'and its punches');
        self::assertCount(2, $reader->allRequests([], '2026-11-01', '2026-11-30', 2), 'at most the limit');
    }

    public function testTheLeavesDashboardGivesAnyRequestsPortalAttachment(): void
    {
        $reader = $this->real();

        self::assertSame('doctor-note.pdf', $reader->attachmentOfRequest(502), 'Alice\'s, to a Leaves Dashboard user');
        self::assertSame('kept.pdf', $reader->attachmentOfRequest(501, 'portal/kept.pdf'), 'kept by the portal');
        self::assertSame('kept.pdf', $reader->attachmentOfRequest(501, 'kept.pdf'), 'kept by the portal, as its store names it');
        self::assertNull($reader->attachmentOfRequest(500), 'ZKBioTime keeps its own files');
        self::assertNull($reader->attachmentOfRequest(9999, 'portal/kept.pdf'), 'no such request');
        // 1.3.50 (audit): only of the leave types the user's Leaves Dashboard pages show.
        self::assertSame('doctor-note.pdf', $reader->attachmentOfRequest(502, null, [30, 31]));
        self::assertNull($reader->attachmentOfRequest(502, null, [31]), 'another leave type');
    }

    public function testWithoutTheGrantTheErrorSaysSo(): void
    {
        $q      = new CatalogueQuery('pgsql', ['FROM att_leave' => static fn (): array => throw new DbException(DbException::QUERY, 'permission denied for table att_leave')]);
        $reader = new LeaveReader(static fn () => $q);

        $this->expectException(DbException::class);
        $reader->requestsOf(1);
    }
}
