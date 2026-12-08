<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Database;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Leave actions in the portal (1.3.19): an approver approves or rejects the stage a request is at
 * (My Approvals), an employee cancels their own pending request (My Leaves). Off unless the
 * administrator turns on *Leave actions in the portal* and grants the portal's database user
 * UPDATE on exactly these columns (docs/DATABASE.md):
 *
 *  - workflow_workflowinstance: approval_status, approval_time, approval_remark, approver
 *  - workflow_nodeinstance:     approval_status, approval_time, approval_remark, active, targeted,
 *                               approver_employee_id
 *
 * Nothing is ever added or deleted, and no other column or table is changed. Each action is one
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
    public function __construct(private readonly \Closure $connect)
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

            if (!$this->approves($pdo, $stage, $approverId)) {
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

    /** @return array<string, mixed>|null */
    private function lockRequest(\PDO $pdo, int $requestId): ?array
    {
        return $this->rows($pdo, 'SELECT id, approval_status, employee_id FROM workflow_workflowinstance WHERE id = :id FOR UPDATE', [':id' => $requestId])[0] ?? null;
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
    private function approves(\PDO $pdo, array $stage, int $employeeId): bool
    {
        if (self::flag($stage['targeted']) && $stage['approver_employee_id'] !== null && (int) $stage['approver_employee_id'] === $employeeId) {
            return true;
        }

        if ($stage['workflow_node_id'] === null) {
            return false;
        }

        return $this->rows($pdo, 'SELECT 1 FROM workflow_workflownode_approver a
            JOIN personnel_employee_flow_role f ON f.workflowrole_id = a.workflowrole_id
            WHERE a.workflownode_id = :node AND f.employee_id = :emp LIMIT 1', [':node' => (int) $stage['workflow_node_id'], ':emp' => $employeeId]) !== [];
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
