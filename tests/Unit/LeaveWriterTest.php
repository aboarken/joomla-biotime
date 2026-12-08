<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Database\DbConfig;
use BiotimePortal\Component\Biotime\Administrator\Database\DbConnector;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveWriter;
use PHPUnit\Framework\TestCase;

/**
 * Leave actions (1.3.19) against the PostgreSQL fixture, as the portal's own database user with
 * exactly the UPDATE grants docs/DATABASE.md gives it. The requests here (9001–9006) are added and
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
        $this->admin?->exec('DELETE FROM workflow_nodeinstance WHERE workflow_instance_id BETWEEN 9001 AND 9099');
        $this->admin?->exec('DELETE FROM att_leave WHERE workflowinstance_ptr_id BETWEEN 9001 AND 9099');
        $this->admin?->exec('DELETE FROM workflow_workflowinstance WHERE id BETWEEN 9001 AND 9099');

        foreach (self::REVOKES as $sql) {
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
}
