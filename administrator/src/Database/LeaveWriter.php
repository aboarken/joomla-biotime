<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Database;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachment;

/**
 * Leave actions in the portal (1.3.19): an approver approves or rejects the stage a request is at
 * (My Approvals), an employee cancels their own pending request (My Leaves). Request Leave
 * (1.3.20, submit()): an employee adds a leave request, see submit(). Off unless the
 * administrator turns on *Leave actions in the portal* and grants the portal's database user
 * UPDATE on exactly these columns (docs/DATABASE.md):
 *
 *  - workflow_workflowinstance: approval_status, approval_time, approval_remark, approver
 *  - workflow_nodeinstance:     approval_status, approval_time, approval_remark, active, targeted,
 *                               approver_employee_id
 *
 * Approve, reject and cancel never add or delete anything, and no other column or table is
 * changed; only Request Leave adds rows (INSERT on three tables, see docs/DATABASE.md). Each action is one
 * transaction: the request and its stages are locked (FOR UPDATE), checked again (still pending,
 * the stage still waiting, the employee still its approver), then changed as ZKBioTime 9.5 does:
 *
 *  - approve: the stage becomes approved (2) with the approver, time and remark and is no longer
 *    active; the next stage becomes the active one; at the last stage the request is approved (2);
 *  - reject: the stage and the request become rejected (3); the stages still waiting are closed (7);
 *  - cancel: the request becomes revoked (4); its stages, none decided yet, are closed (7).
 *
 * The connection is opened for the action only (never kept open), read only by default like every
 * portal connection; only this transaction is made READ WRITE. The statements are fixed here:
 * nothing from the request becomes SQL.
 */
final class LeaveWriter
{
    /** The stage was approved and the next stage is now waiting. */
    public const STAGE_APPROVED = 'stage_approved';
    /** The last stage was approved: the request is approved. */
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    public const OUTCOMES = [self::STAGE_APPROVED, self::APPROVED, self::REJECTED, self::CANCELLED];

    /** Stage status of the stages a rejected or cancelled request no longer needs (as ZKBioTime 9.5 stores it). */
    public const CLOSED = 7;

    /** At most this many characters of a remark are kept (ZKBioTime's stage remark column holds 200). */
    public const REMARK_MAX = 200;

    /** @param \Closure(): \PDO $connect opens a new connection to ZKBioTime's database */
    public function __construct(private readonly \Closure $connect, private readonly bool $departmentScope = false)
    {
    }

    /**
     * Approves or rejects the stage the request is at, as the employee $approverId.
     *
     * @return string self::STAGE_APPROVED, self::APPROVED or self::REJECTED
     *
     * @throws LeaveActionException when refused (nothing was changed)
     * @throws DbException          when the database cannot be reached or the statement fails
     */
    public function decide(int $requestId, int $approverId, string $approverCode, bool $approve, string $remark): string
    {
        $remark = self::remark($remark);

        if (!$approve && $remark === null) {
            throw new LeaveActionException(LeaveActionException::REMARK_REQUIRED);
        }

        return $this->transaction(function (\PDO $pdo) use ($requestId, $approverId, $approverCode, $approve, $remark): string {
            $request = $this->lockRequest($pdo, $requestId);

            if ($request === null) {
                throw new LeaveActionException(LeaveActionException::NOT_FOUND);
            }

            if ((int) $request['employee_id'] === $approverId) {
                throw new LeaveActionException(LeaveActionException::OWN_REQUEST);
            }

            if ((int) $request['approval_status'] !== LeaveReader::PENDING) {
                throw new LeaveActionException(LeaveActionException::NOT_PENDING);
            }

            $stages  = $this->lockStages($pdo, $requestId);
            $current = null;

            foreach ($stages as $i => $s) {
                if (self::flag($s['active']) && $s['approval_time'] === null && (int) $s['approval_status'] === LeaveReader::PENDING) {
                    $current = $i;
                    break;
                }
            }

            if ($current === null) {
                throw new LeaveActionException(LeaveActionException::NO_STAGE);
            }

            $stage = $stages[$current];

            if (!$this->approves($pdo, $stage, $approverId, (int) $request['employee_id'])) {
                throw new LeaveActionException(LeaveActionException::NOT_YOUR_STAGE);
            }

            $this->run($pdo, 'UPDATE workflow_nodeinstance
                SET approval_status = :status, approval_time = now(), approval_remark = :remark, approver_employee_id = :emp, active = FALSE
                WHERE id = :id', [':status' => $approve ? LeaveReader::APPROVED : LeaveReader::REJECTED, ':remark' => $remark, ':emp' => $approverId, ':id' => (int) $stage['id']]);

            if (!$approve) {
                $this->closeWaitingStages($pdo, $requestId);
                $this->finish($pdo, $requestId, LeaveReader::REJECTED, $remark, $approverCode);

                return self::REJECTED;
            }

            // The next stage still waiting becomes the one the request is at.
            foreach (\array_slice($stages, $current + 1) as $s) {
                if ($s['approval_time'] === null && (int) $s['approval_status'] === LeaveReader::PENDING) {
                    $this->run($pdo, 'UPDATE workflow_nodeinstance SET active = TRUE, targeted = TRUE WHERE id = :id', [':id' => (int) $s['id']]);

                    return self::STAGE_APPROVED;
                }
            }

            $this->finish($pdo, $requestId, LeaveReader::APPROVED, $remark, $approverCode);

            return self::APPROVED;
        });
    }

    /**
     * Cancels the employee's own pending request, as long as no stage has been decided yet.
     *
     * @return string self::CANCELLED
     *
     * @throws LeaveActionException when refused (nothing was changed)
     * @throws DbException
     */
    public function cancel(int $requestId, int $employeeId, string $employeeCode, string $remark): string
    {
        $remark = self::remark($remark);

        return $this->transaction(function (\PDO $pdo) use ($requestId, $employeeId, $employeeCode, $remark): string {
            $request = $this->lockRequest($pdo, $requestId);

            // Someone else's request is "not found": the portal never tells whose it is.
            if ($request === null || (int) $request['employee_id'] !== $employeeId) {
                throw new LeaveActionException(LeaveActionException::NOT_FOUND);
            }

            if ((int) $request['approval_status'] !== LeaveReader::PENDING) {
                throw new LeaveActionException(LeaveActionException::NOT_PENDING);
            }

            foreach ($this->lockStages($pdo, $requestId) as $s) {
                if ($s['approval_time'] !== null) {
                    throw new LeaveActionException(LeaveActionException::STARTED);
                }
            }

            $this->closeWaitingStages($pdo, $requestId);
            $this->finish($pdo, $requestId, LeaveReader::REVOKED, $remark, $employeeCode);

            return self::CANCELLED;
        });
    }

    /**
     * Revokes the pending leave requests that have had no approval action for $days days (1.3.26,
     * Integration Settings): none since the request was sent or, when a stage was decided, since
     * the last decision. Their waiting stages are closed, as when an employee cancels one. At
     * most $limit at a time; a request another action holds is left for the next time.
     *
     * @return list<int> the requests revoked
     *
     * @throws DbException
     */
    public function revokeUnanswered(int $days, string $by, string $remark, int $limit = 100): array
    {
        if ($days < 1) {
            return [];
        }

        $remark = self::remark($remark);

        return $this->transaction(function (\PDO $pdo) use ($days, $by, $remark, $limit): array {
            $rows = $this->rows($pdo, 'SELECT w.id FROM workflow_workflowinstance w
                  JOIN att_leave l ON l.workflowinstance_ptr_id = w.id
                 WHERE w.approval_status = :pending
                   AND GREATEST(l.apply_time, (SELECT max(n.approval_time) FROM workflow_nodeinstance n WHERE n.workflow_instance_id = w.id))
                       < now() - make_interval(days => :days)
                 ORDER BY w.id
                 LIMIT :limit
                   FOR UPDATE OF w SKIP LOCKED', [':pending' => LeaveReader::PENDING, ':days' => $days, ':limit' => max(1, $limit)]);

            $revoked = [];

            foreach ($rows as $r) {
                $id = (int) $r['id'];
                $this->lockStages($pdo, $id);
                $this->closeWaitingStages($pdo, $id);
                $this->finish($pdo, $id, LeaveReader::REVOKED, $remark, $by);
                $revoked[] = $id;
            }

            return $revoked;
        });
    }

    /**
     * Request Leave (1.3.20): adds the employee's leave request as ZKBioTime 9.5 stores one made
     * there: the request (pending), its leave, and one stage per step of the approval workflow
     * that applies (the first one waiting). The workflow is ZKBioTime's leave workflow (Is Leave)
     * for this leave type (or every type), the employee's department (or every department) and
     * position (or every position), valid on the leave's first day; the most specific one wins.
     * Without one the request has no stage, and an administrator decides it in ZKBioTime.
     *
     * @return array{id: int, stages: int}
     *
     * The attachment (1.3.21) is LeaveAttachment::store()'s "portal/<name>.pdf", or none.
     *
     * @throws LeaveActionException BAD_TYPE, OVERLAP, NOT_FOUND, NOT_GRANTED (nothing was added)
     * @throws DbException
     */
    public function submit(int $employeeId, LeaveRequest $leave, string $attachment = ''): array
    {
        // Only the portal's own "portal/<name>.pdf" (LeaveAttachment::store()), else none.
        $attachment = LeaveAttachment::stored($attachment) !== null ? $attachment : '';

        return $this->transaction(function (\PDO $pdo) use ($employeeId, $leave, $attachment): array {
            $employee = $this->rows($pdo, 'SELECT id, department_id, position_id FROM personnel_employee WHERE id = :id', [':id' => $employeeId])[0] ?? null;

            if ($employee === null) {
                throw new LeaveActionException(LeaveActionException::NOT_FOUND);
            }

            if ($this->rows($pdo, 'SELECT 1 FROM att_paycode WHERE id = :id AND code_type = :type', [':id' => $leave->payCodeId, ':type' => LeaveReader::LEAVE_CODE_TYPE]) === []) {
                throw new LeaveActionException(LeaveActionException::BAD_TYPE);
            }

            // Two requests sent at once by the same employee are added one after the other.
            $this->rows($pdo, 'SELECT pg_advisory_xact_lock(:key)', [':key' => 0x6274000000 + $employeeId]);

            $start = $leave->start->format('Y-m-d H:i:sP');
            $end   = $leave->end->format('Y-m-d H:i:sP');

            if (
                $this->rows(
                    $pdo,
                    'SELECT 1 FROM att_leave l JOIN workflow_workflowinstance w ON w.id = l.workflowinstance_ptr_id
                WHERE w.employee_id = :emp AND w.approval_status IN (:pending, :approved) AND l.start_time < :end AND l.end_time > :start LIMIT 1',
                    [':emp' => $employeeId, ':pending' => LeaveReader::PENDING, ':approved' => LeaveReader::APPROVED, ':end' => $end, ':start' => $start]
                ) !== []
            ) {
                throw new LeaveActionException(LeaveActionException::OVERLAP);
            }

            $engine = $this->rows($pdo, 'SELECT id FROM workflow_workflowengine
                WHERE is_leave = TRUE
                  AND (leave_type_id = :pay OR leave_type_id IS NULL)
                  AND (departments_id = :dept OR departments_id IS NULL)
                  AND (applicant_position_id = :pos OR applicant_position_id IS NULL)
                  AND (start_date IS NULL OR start_date <= CAST(:day AS date))
                  AND (end_date IS NULL OR end_date >= CAST(:day2 AS date))
                ORDER BY (leave_type_id IS NULL), (applicant_position_id IS NULL), (departments_id IS NULL), id DESC
                LIMIT 1', [
                ':pay'  => $leave->payCodeId,
                ':dept' => $employee['department_id'] === null ? null : (int) $employee['department_id'],
                ':pos'  => $employee['position_id'] === null ? null : (int) $employee['position_id'],
                ':day'  => $leave->start->format('Y-m-d'),
                ':day2' => $leave->start->format('Y-m-d'),
            ])[0]['id'] ?? null;
            $engine = $engine === null ? null : (int) $engine;

            $id = (int) $this->rows($pdo, 'INSERT INTO workflow_workflowinstance (approval_status, employee_id, workflow_engine_id)
                VALUES (:pending, :emp, :engine) RETURNING id', [':pending' => LeaveReader::PENDING, ':emp' => $employeeId, ':engine' => $engine])[0]['id'];

            // As ZKBioTime stores a request made there: no attachment is '' (not NULL).
            $this->run($pdo, 'INSERT INTO att_leave (workflowinstance_ptr_id, start_time, end_time, apply_reason, apply_time, attachment, leave_day, pay_code_id)
                VALUES (:id, :start, :end, :reason, now(), :attachment, :days, :pay)', [
                ':id' => $id, ':start' => $start, ':end' => $end, ':reason' => $leave->reason, ':attachment' => $attachment, ':days' => $leave->days, ':pay' => $leave->payCodeId,
            ]);

            $stages = 0;

            if ($engine !== null) {
                $nodes = $this->rows($pdo, 'SELECT id, node_name, order_id, from_day, to_day FROM workflow_workflownode
                    WHERE workflow_engine_id = :engine ORDER BY order_id, id', [':engine' => $engine]);

                foreach ($nodes as $node) {
                    if (!self::nodeApplies((int) ($node['from_day'] ?? 0), (int) ($node['to_day'] ?? 0), $leave->days)) {
                        continue;
                    }

                    $first = $stages === 0;
                    $this->run($pdo, 'INSERT INTO workflow_nodeinstance (node_name, order_id, approval_status, active, targeted, workflow_instance_id, workflow_node_id)
                        VALUES (:name, :order, :pending, ' . ($first ? 'TRUE, TRUE' : 'FALSE, FALSE') . ', :id, :node)', [
                        ':name' => (string) $node['node_name'], ':order' => (int) $node['order_id'], ':pending' => LeaveReader::PENDING, ':id' => $id, ':node' => (int) $node['id'],
                    ]);
                    $stages++;
                }
            }

            return ['id' => $id, 'stages' => $stages];
        });
    }

    /**
     * Whether a workflow step applies to a leave of this many days. ZKBioTime lets a step apply
     * from / to a number of days; 0 and 0 (as on the server tested) means every leave.
     */
    public static function nodeApplies(int $fromDay, int $toDay, float $days): bool
    {
        if ($fromDay <= 0 && $toDay <= 0) {
            return true;
        }

        return $days >= $fromDay && ($toDay <= 0 || $days <= $toDay);
    }

    /** @return array<string, mixed>|null */
    private function lockRequest(\PDO $pdo, int $requestId): ?array
    {
        // A leave request only (1.3.50): ZKBioTime's other requests (overtime, manual log,
        // training) share the workflow tables and are never decided or cancelled from the portal.
        return $this->rows($pdo, 'SELECT w.id, w.approval_status, w.employee_id FROM workflow_workflowinstance w
            JOIN att_leave l ON l.workflowinstance_ptr_id = w.id WHERE w.id = :id FOR UPDATE OF w', [':id' => $requestId])[0] ?? null;
    }

    /** @return list<array<string, mixed>> in order */
    private function lockStages(\PDO $pdo, int $requestId): array
    {
        return $this->rows($pdo, 'SELECT id, order_id, approval_status, approval_time, active, targeted, approver_employee_id, workflow_node_id
            FROM workflow_nodeinstance WHERE workflow_instance_id = :id ORDER BY order_id, id FOR UPDATE', [':id' => $requestId]);
    }

    /**
     * Whether the employee approves this stage, as My Approvals lists it (LeaveReader::waitingFor):
     * it was sent to them, or its ZKBioTime approver role is one they hold.
     *
     * @param array<string, mixed> $stage
     */
    private function approves(\PDO $pdo, array $stage, int $employeeId, int $applicantId): bool
    {
        if (self::flag($stage['targeted']) && $stage['approver_employee_id'] !== null && (int) $stage['approver_employee_id'] === $employeeId) {
            return true;
        }

        if ($stage['workflow_node_id'] === null) {
            return false;
        }

        return $this->rows($pdo, 'SELECT 1 FROM workflow_workflownode_approver a
            JOIN personnel_employee_flow_role f ON f.workflowrole_id = a.workflowrole_id
            WHERE a.workflownode_id = :node AND f.employee_id = :emp'
            // Integration Settings, "Approvers follow the step's department scope" (1.3.51).
            . ($this->departmentScope ? LeaveReader::scopeSql(':scope_node', ':applicant', ':scope_emp') : '') . ' LIMIT 1',
            [':node' => (int) $stage['workflow_node_id'], ':emp' => $employeeId]
            + ($this->departmentScope ? [':scope_node' => (int) $stage['workflow_node_id'], ':applicant' => $applicantId, ':scope_emp' => $employeeId] : [])) !== [];
    }

    private function closeWaitingStages(\PDO $pdo, int $requestId): void
    {
        $this->run($pdo, 'UPDATE workflow_nodeinstance SET approval_status = :closed
            WHERE workflow_instance_id = :id AND approval_status = :pending AND approval_time IS NULL', [':closed' => self::CLOSED, ':id' => $requestId, ':pending' => LeaveReader::PENDING]);
    }

    private function finish(\PDO $pdo, int $requestId, int $status, ?string $remark, string $by): void
    {
        $this->run($pdo, 'UPDATE workflow_workflowinstance
            SET approval_status = :status, approval_time = now(), approval_remark = :remark, approver = :by
            WHERE id = :id', [':status' => $status, ':remark' => $remark, ':by' => mb_substr($by, 0, 100), ':id' => $requestId]);
    }

    /**
     * @template T
     * @param  \Closure(\PDO): T $work
     * @return T
     */
    private function transaction(\Closure $work): mixed
    {
        $pdo = ($this->connect)();

        try {
            $pdo->beginTransaction();
            // Every portal connection is read only by default: only this transaction may write,
            // and it waits at most 5 seconds for a request someone else is changing.
            $pdo->exec('SET TRANSACTION READ WRITE');
            $pdo->exec("SET LOCAL lock_timeout = '5s'");
            $result = $work($pdo);
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (\PDOException) {
                // The connection is gone: nothing was committed.
            }

            if ($e instanceof \PDOException) {
                if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '42501') {
                    throw new LeaveActionException(LeaveActionException::NOT_GRANTED);
                }

                throw DbException::fromDriver($e, 'query');
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, scalar|null> $params
     * @return list<array<string, mixed>>
     */
    private function rows(\PDO $pdo, string $sql, array $params): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param array<string, scalar|null> $params */
    private function run(\PDO $pdo, string $sql, array $params): void
    {
        $pdo->prepare($sql)->execute($params);
    }

    /** The remark as stored: no markup or control characters, at most REMARK_MAX characters; null when empty. */
    public static function remark(string $remark): ?string
    {
        $remark = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($remark)));

        return $remark === '' ? null : mb_substr($remark, 0, self::REMARK_MAX);
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }
}
