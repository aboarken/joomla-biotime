<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\UnansweredLeaves;
use BiotimePortal\Component\Biotime\Administrator\Cache\UserCacheInterface;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConfig;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConnector;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveRequest;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveWriter;
use BiotimePortal\Component\Biotime\Administrator\Identity\Identity;
use BiotimePortal\Component\Biotime\Tests\Support\MemoryAudit;
use PHPUnit\Framework\TestCase;

/**
 * Leave actions (1.3.19) and Request Leave (1.3.20) against the PostgreSQL fixture, as the
 * portal's own database user with exactly the grants docs/DATABASE.md gives it. The requests here (9001–9006) are added and
 * removed by the test; employees: 1 Alice (holds role 100 = stage node 900), 2 Bob, codes E1, E2.
 */
final class LeaveWriterTest extends TestCase
{
    private const GRANTS = [
        'GRANT UPDATE (approval_status, approval_time, approval_remark, approver, approver_instance) ON workflow_workflowinstance TO joomla_portal',
        'GRANT UPDATE (approval_status, approval_time, approval_remark, active, targeted, approver_employee_id) ON workflow_nodeinstance TO joomla_portal',
    ];

    private const REVOKES = [
        'REVOKE UPDATE (approval_status, approval_time, approval_remark, approver, approver_instance) ON workflow_workflowinstance FROM joomla_portal',
        'REVOKE UPDATE (approval_status, approval_time, approval_remark, active, targeted, approver_employee_id) ON workflow_nodeinstance FROM joomla_portal',
    ];

    /** Request Leave (1.3.20): INSERT on exactly the columns the portal writes, and the two id sequences. */
    private const REQUEST_GRANTS = [
        'GRANT INSERT (approval_status, employee_id, workflow_engine_id) ON workflow_workflowinstance TO joomla_portal',
        'GRANT INSERT (workflowinstance_ptr_id, start_time, end_time, apply_reason, apply_time, attachment, leave_day, pay_code_id) ON att_leave TO joomla_portal',
        'GRANT INSERT (node_name, order_id, approval_status, active, targeted, workflow_instance_id, workflow_node_id) ON workflow_nodeinstance TO joomla_portal',
        'GRANT USAGE ON SEQUENCE workflow_workflowinstance_id_seq, workflow_nodeinstance_id_seq TO joomla_portal',
    ];

    private const REQUEST_REVOKES = [
        'REVOKE INSERT ON workflow_workflowinstance, att_leave, workflow_nodeinstance FROM joomla_portal',
        'REVOKE INSERT (approval_status, employee_id, workflow_engine_id) ON workflow_workflowinstance FROM joomla_portal',
        'REVOKE INSERT (workflowinstance_ptr_id, start_time, end_time, apply_reason, apply_time, attachment, leave_day, pay_code_id) ON att_leave FROM joomla_portal',
        'REVOKE INSERT (node_name, order_id, approval_status, active, targeted, workflow_instance_id, workflow_node_id) ON workflow_nodeinstance FROM joomla_portal',
        'REVOKE USAGE ON SEQUENCE workflow_workflowinstance_id_seq, workflow_nodeinstance_id_seq FROM joomla_portal',
    ];

    private ?\PDO $admin = null;

    private DbConfig $config;

    protected function setUp(): void
    {
        $env   = getenv('BIOTIME_TEST_PG');
        $admin = getenv('BIOTIME_TEST_PG_ADMIN');

        if (!\is_string($env) || $env === '' || !\is_string($admin) || $admin === '' || !\extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('BIOTIME_TEST_PG and BIOTIME_TEST_PG_ADMIN not set');
        }

        [$host, $port, $db, $user, $password] = explode(':', $env, 5);
        $this->config = new DbConfig('pgsql', $host, (int) $port, $db, $user, $password, DbConfig::SSL_REQUIRE);

        [$ah, $ap, $ad, $au, $apw] = explode(':', $admin, 5);
        $this->admin = new \PDO("pgsql:host={$ah};port={$ap};dbname={$ad}", $au, $apw, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->clean();

        foreach (self::GRANTS as $sql) {
            $this->admin->exec($sql);
        }

        // 9001: Bob, two stages (node 900 = Alice's role, then node 901 = nobody's role).
        // 9002: Bob, one stage (node 900). 9003: Bob, two stages, to be rejected.
        // 9004: Alice's own, at node 900. 9005: Bob, no stage (no workflow). 9006: Bob, to cancel.
        $this->admin->exec("INSERT INTO workflow_workflowinstance VALUES
            (9001, NULL, 1, NULL, NULL, NULL, 2, 9), (9002, NULL, 1, NULL, NULL, NULL, 2, 9), (9003, NULL, 1, NULL, NULL, NULL, 2, 9),
            (9004, NULL, 1, NULL, NULL, NULL, 1, 9), (9005, NULL, 1, NULL, NULL, NULL, 2, NULL), (9006, NULL, 1, NULL, NULL, NULL, 2, 9)");
        $this->admin->exec("INSERT INTO att_leave (workflowinstance_ptr_id, start_time, end_time, apply_time, leave_day, pay_code_id)
            SELECT id, '2026-12-08 10:00+00', '2026-12-08 12:30+00', '2026-12-08 08:51+00', 0.31, 30 FROM workflow_workflowinstance WHERE id BETWEEN 9001 AND 9006");
        $this->admin->exec("INSERT INTO workflow_nodeinstance VALUES
            (9101, '0', 1, 1, NULL, NULL, true, true, NULL, 9001, 900), (9102, '1', 2, 1, NULL, NULL, false, false, NULL, 9001, 901),
            (9201, '0', 1, 1, NULL, NULL, true, true, NULL, 9002, 900),
            (9301, '0', 1, 1, NULL, NULL, true, true, NULL, 9003, 900), (9302, '1', 2, 1, NULL, NULL, false, false, NULL, 9003, 901),
            (9401, '0', 1, 1, NULL, NULL, true, true, NULL, 9004, 900),
            (9601, '0', 1, 1, NULL, NULL, true, true, NULL, 9006, 900), (9602, '1', 2, 1, NULL, NULL, false, false, NULL, 9006, 901)");
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null) {
            $this->clean();
            $this->admin = null;
        }
    }

    private function clean(): void
    {
        // 9001-9099 are added here; from 1001 on, by Request Leave (the sequences start again at 1001).
        $this->admin?->exec('DELETE FROM workflow_nodeinstance WHERE workflow_instance_id > 1000');
        $this->admin?->exec('DELETE FROM att_leave WHERE workflowinstance_ptr_id > 1000');
        $this->admin?->exec('DELETE FROM workflow_workflowinstance WHERE id > 1000');
        $this->admin?->exec("SELECT setval('workflow_workflowinstance_id_seq', 1000), setval('workflow_nodeinstance_id_seq', 1000)");

        foreach ([...self::REVOKES, ...self::REQUEST_REVOKES] as $sql) {
            $this->admin?->exec($sql);
        }
    }

    private function writer(): LeaveWriter
    {
        return new LeaveWriter(fn (): \PDO => (new DbConnector())->connectForAction($this->config));
    }

    /** @return array<string, mixed> */
    private function request(int $id): array
    {
        return $this->admin->query('SELECT approval_status, approval_time IS NOT NULL AS decided, approval_remark, approver FROM workflow_workflowinstance WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<array{0: int, 1: bool, 2: bool, 3: bool, 4: ?int, 5: ?string}> status, decided, active, targeted, approver, remark */
    private function stages(int $id): array
    {
        return array_map(
            static fn (array $s): array => [(int) $s['approval_status'], (bool) $s['decided'], (bool) $s['active'], (bool) $s['targeted'], $s['approver_employee_id'] === null ? null : (int) $s['approver_employee_id'], $s['approval_remark']],
            $this->admin->query('SELECT approval_status, approval_time IS NOT NULL AS decided, active, targeted, approver_employee_id, approval_remark FROM workflow_nodeinstance WHERE workflow_instance_id = ' . $id . ' ORDER BY order_id')->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    private function refused(string $kind, \Closure $action): void
    {
        try {
            $action();
            self::fail('not refused: ' . $kind);
        } catch (LeaveActionException $e) {
            self::assertSame($kind, $e->getKind());
        }
    }

    public function testApprovingMovesTheRequestToTheNextStageAndTheLastStageApprovesIt(): void
    {
        self::assertSame(LeaveWriter::STAGE_APPROVED, $this->writer()->decide(9001, 1, 'E1', true, '  Fine <b>by</b> me '));
        self::assertSame([[2, true, false, true, 1, 'Fine by me'], [1, false, true, true, null, null]], $this->stages(9001), 'stage 1 approved, stage 2 now waiting');
        self::assertSame(LeaveReader::PENDING, (int) $this->request(9001)['approval_status'], 'still pending');

        // Stage 2 belongs to a role Alice does not hold.
        $this->refused(LeaveActionException::NOT_YOUR_STAGE, fn () => $this->writer()->decide(9001, 1, 'E1', true, ''));

        self::assertSame(LeaveWriter::APPROVED, $this->writer()->decide(9002, 1, 'E1', true, ''));
        self::assertSame([[2, true, false, true, 1, null]], $this->stages(9002));
        self::assertSame(['approval_status' => 2, 'decided' => true, 'approval_remark' => null, 'approver' => 'E1'], $this->request(9002));

        $this->refused(LeaveActionException::NOT_PENDING, fn () => $this->writer()->decide(9002, 1, 'E1', true, ''));
    }

    public function testAStepThatIsNotOverallIsApprovedOnlyFromTheApplicantsDepartmentLine(): void
    {
        // 1.3.51 (audit), Integration Settings "Approvers follow the step's department scope".
        // Node 900 is not "overall"; Alice (department 10) is above Bob's department 11.
        $config = $this->config;
        $scoped = new LeaveWriter(fn (): \PDO => (new DbConnector())->connectForAction($this->config), true);
        $reader = static fn (): LeaveReader => new LeaveReader(static fn () => (new DbConnector())->connect($config), 'Asia/Riyadh', true);

        self::assertContains(9002, array_column($reader()->waitingFor(1), 'id'));
        self::assertSame(LeaveWriter::APPROVED, $scoped->decide(9002, 1, 'E1', true, ''));

        try {
            // Alice moves to a department beside Bob's: no longer her stage, in the list or by its id.
            $this->admin->exec("INSERT INTO personnel_department VALUES (12, 'OPS', 'Operations', NULL, NULL)");
            $this->admin->exec('UPDATE personnel_employee SET department_id = 12 WHERE id = 1');
            self::assertNotContains(9003, array_column($reader()->waitingFor(1), 'id'));
            $this->refused(LeaveActionException::NOT_YOUR_STAGE, static fn () => $scoped->decide(9003, 1, 'E1', true, ''));
            // The switch off: every role holder, as before.
            self::assertContains(9003, array_column((new LeaveReader(static fn () => (new DbConnector())->connect($config), 'Asia/Riyadh'))->waitingFor(1), 'id'));

            // An "overall" step: any holder of the role.
            $this->admin->exec('UPDATE workflow_workflownode SET approver_by_overall = TRUE WHERE id = 900');
            self::assertContains(9003, array_column($reader()->waitingFor(1), 'id'));
            self::assertSame(LeaveWriter::STAGE_APPROVED, $scoped->decide(9003, 1, 'E1', true, ''));
        } finally {
            $this->admin->exec('UPDATE workflow_workflownode SET approver_by_overall = FALSE WHERE id = 900');
            $this->admin->exec('UPDATE personnel_employee SET department_id = 10 WHERE id = 1');
            $this->admin->exec('DELETE FROM personnel_department WHERE id = 12');
        }
    }

    public function testRejectingNeedsARemarkAndClosesTheOtherStages(): void
    {
        $this->refused(LeaveActionException::REMARK_REQUIRED, fn () => $this->writer()->decide(9003, 1, 'E1', false, '   '));
        self::assertSame(1, (int) $this->request(9003)['approval_status'], 'nothing changed');

        self::assertSame(LeaveWriter::REJECTED, $this->writer()->decide(9003, 1, 'E1', false, 'No cover'));
        self::assertSame([[3, true, false, true, 1, 'No cover'], [LeaveWriter::CLOSED, false, false, false, null, null]], $this->stages(9003));
        self::assertSame(['approval_status' => 3, 'decided' => true, 'approval_remark' => 'No cover', 'approver' => 'E1'], $this->request(9003));
    }

    public function testNobodyDecidesTheirOwnRequestOrOneWithoutAStage(): void
    {
        $this->refused(LeaveActionException::OWN_REQUEST, fn () => $this->writer()->decide(9004, 1, 'E1', true, ''));
        $this->refused(LeaveActionException::NO_STAGE, fn () => $this->writer()->decide(9005, 1, 'E1', true, ''));
        $this->refused(LeaveActionException::NOT_FOUND, fn () => $this->writer()->decide(9099, 1, 'E1', true, ''));
        // Bob holds no approver role.
        $this->refused(LeaveActionException::NOT_YOUR_STAGE, fn () => $this->writer()->decide(9004, 2, 'E2', true, ''));
        // 1.3.50 (audit): a request of ZKBioTime that is no leave (overtime, manual log: the same
        // workflow tables, no att_leave row) is neither decided nor cancelled from the portal.
        $this->admin->exec('INSERT INTO workflow_workflowinstance VALUES (9007, NULL, 1, NULL, NULL, NULL, 2, 9)');
        $this->admin->exec("INSERT INTO workflow_nodeinstance VALUES (9701, '0', 1, 1, NULL, NULL, true, true, NULL, 9007, 900)");
        $this->refused(LeaveActionException::NOT_FOUND, fn () => $this->writer()->decide(9007, 1, 'E1', true, ''));
        $this->refused(LeaveActionException::NOT_FOUND, fn () => $this->writer()->cancel(9007, 2, 'E2', ''));
        self::assertSame(1, (int) $this->request(9007)['approval_status'], 'still pending');
        self::assertSame([[1, false, true, true, null, null]], $this->stages(9004), 'nothing changed');
    }

    public function testAnEmployeeCancelsOnlyTheirOwnRequestBeforeAnyStageIsDecided(): void
    {
        $this->refused(LeaveActionException::NOT_FOUND, fn () => $this->writer()->cancel(9006, 1, 'E1', ''));

        self::assertSame(LeaveWriter::CANCELLED, $this->writer()->cancel(9006, 2, 'E2', 'Plans changed'));
        self::assertSame(['approval_status' => 4, 'decided' => true, 'approval_remark' => 'Plans changed', 'approver' => 'E2'], $this->request(9006));
        self::assertSame([LeaveWriter::CLOSED, LeaveWriter::CLOSED], array_column($this->stages(9006), 0), 'as ZKBioTime closes the stages of a revoked request');

        $this->refused(LeaveActionException::NOT_PENDING, fn () => $this->writer()->cancel(9006, 2, 'E2', ''));

        $this->writer()->decide(9001, 1, 'E1', true, '');
        $this->refused(LeaveActionException::STARTED, fn () => $this->writer()->cancel(9001, 2, 'E2', ''));
    }

    public function testWithoutTheGrantsNothingIsChanged(): void
    {
        foreach (self::REVOKES as $sql) {
            $this->admin->exec($sql);
        }

        $this->refused(LeaveActionException::NOT_GRANTED, fn () => $this->writer()->decide(9002, 1, 'E1', true, ''));
        self::assertSame([[1, false, true, true, null, null]], $this->stages(9002));
    }

    public function testThePortalsOtherConnectionsStayReadOnly(): void
    {
        $this->writer()->decide(9002, 1, 'E1', true, '');

        $pdo = (new DbConnector())->connectForAction($this->config);
        self::assertSame('on', $pdo->query('SHOW default_transaction_read_only')->fetchColumn(), 'read only unless the action makes its own transaction READ WRITE');

        try {
            $pdo->exec('UPDATE workflow_workflowinstance SET approval_remark = NULL WHERE id = 9002');
            self::fail('a statement outside the action\'s transaction wrote');
        } catch (\PDOException $e) {
            self::assertSame('25006', $e->errorInfo[0] ?? '', 'read-only transaction');
        }
    }

    public function testTheRemarkIsCleanedAndShortened(): void
    {
        self::assertNull(LeaveWriter::remark("  \n\t "));
        self::assertSame('a b', LeaveWriter::remark("a\nb"));
        self::assertSame(LeaveWriter::REMARK_MAX, mb_strlen((string) LeaveWriter::remark(str_repeat('é', 300))));
    }

    private function leave(int $payCode, string $from, string $to = '', string $fromTime = '', string $toTime = '', string $reason = 'Visit'): LeaveRequest
    {
        // Friday and Saturday are the weekend; "today" is Tuesday 8 December 2026. To and the
        // reason are required (1.3.21): an empty To here is the same day.
        return LeaveRequest::from($payCode, $from, $to !== '' ? $to : $from, $fromTime, $toTime, $reason, new \DateTimeZone('Asia/Riyadh'), [5, 6], '2026-12-08');
    }

    private function grantRequests(): void
    {
        foreach (self::REQUEST_GRANTS as $sql) {
            $this->admin->exec($sql);
        }
    }

    /** @return array<string, mixed> */
    private function added(int $id): array
    {
        return $this->admin->query("SELECT w.approval_status, w.employee_id, w.workflow_engine_id, w.approval_time, to_char(l.start_time AT TIME ZONE 'Asia/Riyadh', 'YYYY-MM-DD HH24:MI') AS start_time,
            to_char(l.end_time AT TIME ZONE 'Asia/Riyadh', 'YYYY-MM-DD HH24:MI') AS end_time, l.apply_reason, l.attachment, l.leave_day::text AS leave_day, l.pay_code_id, l.apply_time IS NOT NULL AS applied
            FROM workflow_workflowinstance w JOIN att_leave l ON l.workflowinstance_ptr_id = w.id WHERE w.id = " . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    public function testARequestIsAddedWithTheStagesOfItsLeaveWorkflow(): void
    {
        $this->grantRequests();

        // Bob (department 11), Annual Leave, Monday 14 to Thursday 17 December: workflow 9, two steps.
        $added = $this->writer()->submit(2, $this->leave(30, '14-12-2026', '17-12-2026', '', '', '  Family <i>visit</i> '));
        self::assertSame(['id' => 1001, 'stages' => 2], $added);
        self::assertSame([
            'approval_status' => 1, 'employee_id' => 2, 'workflow_engine_id' => 9, 'approval_time' => null,
            'start_time' => '2026-12-14 00:00', 'end_time' => '2026-12-17 23:59', 'apply_reason' => 'Family visit', 'attachment' => '',
            'leave_day' => '4', 'pay_code_id' => 30, 'applied' => true,
        ], $this->added(1001));
        self::assertSame([[1, false, true, true, null, null], [1, false, false, false, null, null]], $this->stages(1001), 'the first stage waits, the second comes next');

        // It is now on Alice's My Approvals, and she can approve it as one made in ZKBioTime.
        self::assertSame(LeaveWriter::STAGE_APPROVED, $this->writer()->decide(1001, 1, 'E1', true, ''));

        // Sick Leave: its only workflow (7) ended in August, so the request has no stage. With
        // the portal's attachment (1.3.21); anything else in its place is not stored.
        self::assertSame(['id' => 1002, 'stages' => 0], $this->writer()->submit(2, $this->leave(31, '21-12-2026'), 'portal/sick-note.pdf'));
        self::assertNull($this->added(1002)['workflow_engine_id']);
        self::assertSame('portal/sick-note.pdf', $this->added(1002)['attachment']);

        // Alice (department 10): no workflow either. Part of a day: 2½ hours = 0.31 days.
        self::assertSame(['id' => 1003, 'stages' => 0], $this->writer()->submit(1, $this->leave(30, '2026-12-22', '', '10:00', '12:30'), '../../etc/passwd'));
        self::assertSame('', $this->added(1003)['attachment']);
        self::assertSame(['2026-12-22 10:00', '2026-12-22 12:30', '0.31'], [$this->added(1003)['start_time'], $this->added(1003)['end_time'], $this->added(1003)['leave_day']]);
    }

    public function testARequestIsRefusedWhenItOverlapsOrIsNoLeaveTypeAndNothingIsAdded(): void
    {
        $this->grantRequests();
        $count = fn (): int => (int) $this->admin->query('SELECT count(*) FROM workflow_workflowinstance')->fetchColumn();
        $before = $count();

        // 9001 (pending, 8 December 10:00-12:30 UTC) and 501 (approved) are Bob's.
        $this->refused(LeaveActionException::OVERLAP, fn () => $this->writer()->submit(2, $this->leave(30, '08-12-2026')));
        // Normal OT is an overtime code, not a leave type.
        $this->refused(LeaveActionException::BAD_TYPE, fn () => $this->writer()->submit(2, $this->leave(5, '14-12-2026')));
        $this->refused(LeaveActionException::NOT_FOUND, fn () => $this->writer()->submit(99, $this->leave(30, '14-12-2026')));
        self::assertSame($before, $count());

        // Two requests on one day: the second overlaps, until the first is cancelled.
        self::assertSame(1001, $this->writer()->submit(2, $this->leave(30, '14-12-2026'))['id']);
        $this->refused(LeaveActionException::OVERLAP, fn () => $this->writer()->submit(2, $this->leave(31, '13-12-2026', '15-12-2026')));
        $this->writer()->cancel(1001, 2, 'E2', '');
        self::assertSame(1002, $this->writer()->submit(2, $this->leave(31, '13-12-2026', '15-12-2026'))['id']);
    }

    public function testARequestWithNoApprovalActionForTheDaysChosenIsRevoked(): void
    {
        // The fixture's own pending requests (500, 502, 503) are recent here, and put back after.
        $saved = $this->admin->query('SELECT workflowinstance_ptr_id, apply_time FROM att_leave WHERE workflowinstance_ptr_id IN (500, 502, 503)')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->admin->exec("UPDATE att_leave SET apply_time = now() WHERE workflowinstance_ptr_id IN (500, 502, 503)");

        try {
            // 9001: sent 8 days ago, nothing decided: revoked. 9002: sent 6 days ago: kept.
            // 9003: sent 20 days ago, its first stage approved 2 days ago: kept (the last action counts).
            // 9006: sent 30 days ago, first stage approved 10 days ago: revoked. 9004: already approved: kept.
            $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '8 days' WHERE workflowinstance_ptr_id = 9001");
            $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '6 days' WHERE workflowinstance_ptr_id IN (9002, 9005)");
            $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '20 days' WHERE workflowinstance_ptr_id = 9003");
            $this->admin->exec("UPDATE workflow_nodeinstance SET approval_status = 2, approval_time = now() - interval '2 days', active = FALSE WHERE id = 9301");
            $this->admin->exec("UPDATE workflow_nodeinstance SET active = TRUE, targeted = TRUE WHERE id = 9302");
            $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '30 days' WHERE workflowinstance_ptr_id IN (9004, 9006)");
            $this->admin->exec("UPDATE workflow_nodeinstance SET approval_status = 2, approval_time = now() - interval '10 days', active = FALSE WHERE id = 9601");
            $this->admin->exec("UPDATE workflow_nodeinstance SET active = TRUE, targeted = TRUE WHERE id = 9602");
            $this->admin->exec("UPDATE workflow_workflowinstance SET approval_status = 2, approval_time = now() WHERE id = 9004");

            self::assertSame([9001, 9006], $this->writer()->revokeUnanswered(7, 'portal', 'Revoked automatically: no approval action for 7 days.'));

            self::assertSame(['approval_status' => 4, 'decided' => true, 'approval_remark' => 'Revoked automatically: no approval action for 7 days.', 'approver' => 'portal'], $this->request(9001));
            self::assertSame([[7, false, true, true, null, null], [7, false, false, false, null, null]], $this->stages(9001), 'its waiting stages are closed');
            self::assertSame(4, $this->request(9006)['approval_status']);
            self::assertSame([[2, true, false, true, null, null], [7, false, true, true, null, null]], $this->stages(9006), 'the decided stage stays as it was');

            foreach ([9002, 9003, 9005] as $kept) {
                self::assertSame(1, $this->request($kept)['approval_status'], 'still pending: ' . $kept);
            }

            self::assertSame(2, $this->request(9004)['approval_status']);
            self::assertSame([], $this->writer()->revokeUnanswered(7, 'portal', 'again'), 'nothing left to revoke');

            // 1.3.52, the scheduled task and the page loads share UnansweredLeaves: the request is
            // revoked, written in the audit log (no user: the task), and the lists are forgotten.
            $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '9 days' WHERE workflowinstance_ptr_id = 9002");
            $audit = new MemoryAudit();
            $cache = new class () implements UserCacheInterface {
                /** @var list<string> */
                public array $forgotten = [];

                public function get(Identity $identity, string $key, bool $stale = true): ?array
                {
                    return null;
                }

                public function getMany(array $items, bool $stale = true): array
                {
                    return [];
                }

                public function set(Identity $identity, string $key, array $value, ?int $ttl = null): void
                {
                }

                public function allowStale(bool $allow): void
                {
                }

                public function forgetForAll(string $key): void
                {
                    $this->forgotten[] = $key;
                }

                public function forgetEmployee(string $empCode): void
                {
                    $this->forgotten[] = 'employee ' . $empCode;
                }

                public function staleSince(): ?int
                {
                    return null;
                }
            };
            $config = $this->config;
            $leaves = new UnansweredLeaves($this->writer(), new LeaveReader(static fn () => (new DbConnector())->connect($config), 'Asia/Riyadh'), $audit, $cache);

            self::assertSame([], $leaves->revoke(0, 'off'), 'the setting is off');
            self::assertSame([9002], $leaves->revoke(7, 'Revoked automatically: no approval action for 7 days.'));
            self::assertSame(4, $this->request(9002)['approval_status']);
            self::assertSame([['user' => 0, 'action' => 'leave.autorevoke', 'result' => 'ok', 'detail' => 'request 9002: revoked, no approval action for 7 day(s)', 'actor' => 0]], $audit->records);
            self::assertSame([...UnansweredLeaves::CACHED_LISTS, 'employee E2'], $cache->forgotten, 'the lists and the employee\'s months are read again');
            self::assertSame([], $this->writer()->revokeUnanswered(0, 'portal', 'off'), 'off');
        } finally {
            $update = $this->admin->prepare('UPDATE att_leave SET apply_time = :t WHERE workflowinstance_ptr_id = :id');

            foreach ($saved as $id => $time) {
                $update->execute([':t' => $time, ':id' => $id]);
            }
        }
    }

    public function testUnansweredRequestsAreNotRevokedWithoutTheUpdateGrants(): void
    {
        foreach (self::REVOKES as $sql) {
            $this->admin->exec($sql);
        }

        $this->admin->exec("UPDATE att_leave SET apply_time = now() - interval '8 days' WHERE workflowinstance_ptr_id = 9001");
        $this->refused(LeaveActionException::NOT_GRANTED, fn () => $this->writer()->revokeUnanswered(7, 'portal', 'x'));
        self::assertSame(1, $this->request(9001)['approval_status']);
    }

    public function testWithoutTheInsertGrantsNoRequestIsAdded(): void
    {
        $this->refused(LeaveActionException::NOT_GRANTED, fn () => $this->writer()->submit(2, $this->leave(30, '14-12-2026')));
        self::assertSame(0, (int) $this->admin->query('SELECT count(*) FROM workflow_workflowinstance WHERE id BETWEEN 1001 AND 9000')->fetchColumn());
    }

    public function testAWorkflowStepAppliesToTheDaysItIsSetFor(): void
    {
        self::assertTrue(LeaveWriter::nodeApplies(0, 0, 0.25), 'from 0 to 0: every leave');
        self::assertTrue(LeaveWriter::nodeApplies(3, 0, 5.0), 'from 3 days, no upper limit');
        self::assertFalse(LeaveWriter::nodeApplies(3, 0, 2.0));
        self::assertTrue(LeaveWriter::nodeApplies(1, 2, 2.0));
        self::assertFalse(LeaveWriter::nodeApplies(1, 2, 2.5));
    }
}
