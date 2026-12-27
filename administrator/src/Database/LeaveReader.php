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
 * My Leaves and My Approvals (1.1.0): leave requests and their approval stages, read from
 * ZKBioTime's database (read-only; the requests are made and approved in ZKBioTime).
 *
 *  - A leave request is a workflow instance (workflow_workflowinstance: employee, overall status)
 *    with its leave (att_leave: dates, days, reason, attachment, leave type = att_paycode).
 *  - Each approval stage of a request is a node instance (workflow_nodeinstance: order, status,
 *    who decided and when, remark; `active` marks the stage the request is at).
 *  - Who approves a stage: the ZKBioTime roles of the stage (workflow_workflownode_approver), held
 *    by employees (personnel_employee_flow_role); or the employee a stage was sent to (targeted).
 *
 * Only the logged-in employee's own requests, or those waiting for them or decided by them, are
 * read; the Leaves Dashboard (1.3.36, its own Joomla permission) reads every employee's. The attachment is only its file name (the file stays on the ZKBioTime server).
 */
final class LeaveReader
{
    /** At most this many requests per list. */
    public const MAX_ROWS = 200;

    /**
     * ZKBioTime's approval statuses (1.1.1, as stored on a ZKBioTime 9.5 server: an approved
     * request is 2): 1 pending, 2 approved, 3 rejected, 4 revoked.
     */
    public const PENDING  = 1;
    public const APPROVED = 2;
    public const REJECTED = 3;
    public const REVOKED  = 4;

    /** att_paycode.code_type of leave types (ZKBioTime 9.5: 3; overtime codes are 2). */
    public const LEAVE_CODE_TYPE = 3;

    /** A stage of a finished request that was never decided (no time; e.g. status 7 on a real server). */
    public const NOT_DECIDED = -1;

    /** A request with one of these statuses is finished: none of its stages is waiting any more. */
    public const FINISHED = [self::APPROVED, self::REJECTED, self::REVOKED];

    private ?Query $query = null;

    /**
     * @param \Closure(): Query $connect   opens the connection when first needed
     * @param string            $timezone  the ZKBioTime server's time zone: dates are shown in it
     */
    /** Punches of at most this many days per request (a long leave: the first ones with punches). */
    public const PUNCH_DAYS = 7;

    /** At most this many punches a day. */
    public const PUNCH_MAX = 12;

    public function __construct(private readonly \Closure $connect, private readonly string $timezone = 'UTC', private readonly bool $departmentScope = false)
    {
    }

    /**
     * Integration Settings, "Approvers follow the step's department scope" (1.3.51): a workflow
     * step that is not "overall" (workflow_workflownode.approver_by_overall) is approved only by
     * role holders of the applicant's department or of one above it. SQL to add to the check of the
     * approver's role; each argument is a column or a placeholder of the statement.
     */
    public static function scopeSql(string $node, string $applicant, string $approver): string
    {
        return " AND (COALESCE((SELECT sn.approver_by_overall FROM workflow_workflownode sn WHERE sn.id = {$node}), TRUE)
                 OR EXISTS (WITH RECURSIVE up(id, parent, depth) AS (
                        SELECT d.id, d.parent_dept_id, 0 FROM personnel_department d
                          JOIN personnel_employee ap ON ap.department_id = d.id WHERE ap.id = {$applicant}
                        UNION ALL
                        SELECT d.id, d.parent_dept_id, up.depth + 1 FROM personnel_department d JOIN up ON d.id = up.parent WHERE up.depth < 20)
                    SELECT 1 FROM up JOIN personnel_employee ae ON ae.department_id = up.id WHERE ae.id = {$approver}))";
    }

    /**
     * The employee's own leave requests, newest first, with their stages.
     *
     * @return list<array<string, mixed>>
     *
     * @throws DbException QUERY when the tables cannot be read (not granted), else when unreachable
     */
    public function requestsOf(int $employeeId): array
    {
        $rows = $this->q()->rows(self::SELECT . self::FROM . ' WHERE w.employee_id = :emp ORDER BY l.apply_time DESC, w.id DESC LIMIT ' . self::MAX_ROWS, [':emp' => $employeeId]);

        return $this->withPunches($this->withStages(array_map(fn (array $r): array => $this->request($r), $rows)));
    }

    /**
     * Requests waiting at a stage this employee approves: the stage the request is at (active, not
     * decided yet) lists one of the employee's ZKBioTime approver roles, or was sent to them.
     * Oldest first (the longest waiting at the top).
     *
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function waitingFor(int $employeeId): array
    {
        $rows = $this->q()->rows(
            self::SELECT . ', ni.id AS approval_id' . self::FROM . '
             JOIN workflow_nodeinstance ni ON ni.workflow_instance_id = w.id
            WHERE ni.active = TRUE AND ni.approval_time IS NULL
              AND w.approval_status NOT IN (' . implode(',', self::FINISHED) . ')
              AND w.employee_id <> :self
              AND ((ni.targeted = TRUE AND ni.approver_employee_id = :emp)
                   OR EXISTS (SELECT 1 FROM workflow_workflownode_approver a
                                JOIN personnel_employee_flow_role f ON f.workflowrole_id = a.workflowrole_id
                               WHERE a.workflownode_id = ni.workflow_node_id AND f.employee_id = :role_emp'
                               . ($this->departmentScope ? self::scopeSql('a.workflownode_id', 'w.employee_id', ':scope_emp') : '') . '))
            ORDER BY l.apply_time ASC, w.id ASC LIMIT ' . self::MAX_ROWS,
            [':emp' => $employeeId, ':self' => $employeeId, ':role_emp' => $employeeId] + ($this->departmentScope ? [':scope_emp' => $employeeId] : [])
        );

        return $this->withPunches($this->withStages($this->unique(array_map(fn (array $r): array => $this->request($r) + ['approval_id' => (int) $r['approval_id']], $rows))));
    }

    /**
     * Stages this employee decided (approved or rejected), most recent first, with the request.
     *
     * @return list<array<string, mixed>> each request with 'decision' => the employee's stage
     *
     * @throws DbException
     */
    public function decidedBy(int $employeeId): array
    {
        $rows = $this->q()->rows(
            self::SELECT . ', ni.id AS decision_id, ni.node_name AS decision_stage, ni.approval_status AS decision_status,
                    ni.approval_time AS decision_time, ni.approval_remark AS decision_remark' . self::FROM . '
             JOIN workflow_nodeinstance ni ON ni.workflow_instance_id = w.id
            WHERE ni.approver_employee_id = :emp AND ni.approval_time IS NOT NULL
            ORDER BY ni.approval_time DESC LIMIT ' . self::MAX_ROWS,
            [':emp' => $employeeId]
        );

        return $this->withPunches($this->withStages(array_map(function (array $r): array {
            return $this->request($r) + ['approval_id' => (int) $r['decision_id'], 'decision' => [
                'stage'  => self::text($r['decision_stage'] ?? null) ?? '',
                'status' => (int) ($r['decision_status'] ?? -1),
                'time'   => $this->time($r['decision_time'] ?? null),
                'remark' => self::text($r['decision_remark'] ?? null, 500),
            ]];
        }, $rows)));
    }

    /** Leaves Dashboard (1.3.36): at most this many requests on one page. */
    public const BOARD_MAX = 500;

    /**
     * Leaves Dashboard (1.3.36): every employee's leave requests that touch the days From – To
     * ("Y-m-d", the ZKBioTime server's days), newest leave first, with their stages and punches.
     * Only the leave types (pay code ids) given; none: every leave type.
     *
     * @param list<int> $payCodes
     *
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function allRequests(array $payCodes, string $from, string $to, int $limit = self::BOARD_MAX): array
    {
        $types  = array_values(array_unique(array_filter(array_map('intval', $payCodes), static fn (int $i): bool => $i > 0)));
        $params = [':from' => $from, ':to' => $to, ':tz1' => $this->timezone, ':tz2' => $this->timezone];
        $where  = ' WHERE l.start_time < ((CAST(:to AS date) + 1)::timestamp AT TIME ZONE :tz1)
                      AND l.end_time >= (CAST(:from AS date)::timestamp AT TIME ZONE :tz2)';

        if ($types !== []) {
            // Integers only (cast above), so the list is safe in the statement.
            $where .= ' AND l.pay_code_id IN (' . implode(',', $types) . ')';
        }

        $rows = $this->q()->rows(
            self::SELECT . self::FROM . $where . ' ORDER BY l.start_time DESC, w.id DESC LIMIT ' . max(1, min($limit, self::BOARD_MAX)),
            $params
        );

        return $this->withPunches($this->withStages(array_map(fn (array $r): array => $this->request($r), $rows)));
    }

    /**
     * The portal's attachment of a request (1.3.21), for the employee who sent it and its
     * approvers: whoever decided or was sent one of its stages, and the approver roles of the stage
     * it is waiting at (as My Approvals lists it). Null for anyone else, or when the request has no
     * attachment of the portal.
     *
     * $kept (1.3.26): the file the portal recorded for the request (LeaveAttachmentStore), which
     * wins over ZKBioTime's attachment field (empty unless Integration Settings writes it there).
     *
     * @return string|null the file's name in the attachments folder
     *
     * @throws DbException
     */
    public function attachmentFor(int $requestId, int $employeeId, ?string $kept = null): ?string
    {
        $rows = $this->q()->rows(
            'SELECT l.attachment FROM att_leave l
               JOIN workflow_workflowinstance w ON w.id = l.workflowinstance_ptr_id
              WHERE w.id = :id
                AND (w.employee_id = :owner
                     OR EXISTS (SELECT 1 FROM workflow_nodeinstance ni WHERE ni.workflow_instance_id = w.id AND ni.approver_employee_id = :emp)
                     OR EXISTS (SELECT 1 FROM workflow_nodeinstance ni
                                  JOIN workflow_workflownode_approver a ON a.workflownode_id = ni.workflow_node_id
                                  JOIN personnel_employee_flow_role f ON f.workflowrole_id = a.workflowrole_id
                                 WHERE ni.workflow_instance_id = w.id AND ni.active = TRUE AND ni.approval_time IS NULL AND f.employee_id = :role_emp'
                                 // Only while the request waits there (1.3.53), as My Approvals lists it: not
                                 // once it was approved as a whole, rejected or revoked (its stage row can stay active).
                                 . ' AND w.approval_status NOT IN (' . implode(',', self::FINISHED) . ')'
                                 . ($this->departmentScope ? self::scopeSql('a.workflownode_id', 'w.employee_id', ':scope_emp') : '') . '))',
            [':id' => $requestId, ':owner' => $employeeId, ':emp' => $employeeId, ':role_emp' => $employeeId] + ($this->departmentScope ? [':scope_emp' => $employeeId] : [])
        );

        if ($rows === []) {
            return null;
        }

        return LeaveAttachment::kept($kept) ?? LeaveAttachment::stored(self::text($rows[0]['attachment'] ?? null, 255));
    }

    /**
     * A request's portal attachment for the Leaves Dashboard (1.3.36), whose users may see every
     * employee's requests (Joomla permission zkb.leavesboard.view, checked by the caller).
     *
     * @param list<int> $payCodes only a request of these leave types (1.3.50: the types the
     *                            user's Leaves Dashboard pages show); empty: every type
     *
     * @throws DbException
     */
    public function attachmentOfRequest(int $requestId, ?string $kept = null, array $payCodes = []): ?string
    {
        $types = array_values(array_unique(array_filter(array_map('intval', $payCodes), static fn (int $i): bool => $i > 0)));
        // Integers only (cast above), so the list is safe in the statement.
        $rows  = $this->q()->rows('SELECT l.attachment FROM att_leave l WHERE l.workflowinstance_ptr_id = :id'
            . ($types !== [] ? ' AND l.pay_code_id IN (' . implode(',', $types) . ')' : ''), [':id' => $requestId]);

        if ($rows === []) {
            return null;
        }

        return LeaveAttachment::kept($kept) ?? LeaveAttachment::stored(self::text($rows[0]['attachment'] ?? null, 255));
    }

    /**
     * The employee code of the employee a leave request belongs to; null when there is none.
     *
     * @throws DbException
     */
    public function ownerCode(int $requestId): ?string
    {
        $rows = $this->q()->rows('SELECT e.emp_code FROM workflow_workflowinstance w JOIN personnel_employee e ON e.id = w.employee_id WHERE w.id = :id', [':id' => $requestId]);

        return self::text($rows[0]['emp_code'] ?? null, 50);
    }

    /**
     * ZKBioTime's leave types (pay codes of type leave), by name: Request Leave's list (1.3.20).
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws DbException
     */
    public function leaveTypes(): array
    {
        $rows = $this->q()->rows('SELECT id, name FROM att_paycode WHERE code_type = :type ORDER BY name, id', [':type' => self::LEAVE_CODE_TYPE]);

        return array_values(array_filter(array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => self::text($r['name'] ?? null) ?? ''], $rows), static fn (array $t): bool => $t['name'] !== ''));
    }

    /** The columns of a request; FROM: the tables they come from (decidedBy() adds columns between). */
    private const SELECT = 'SELECT w.id, w.approval_status, w.approval_time, w.approval_remark,
                    l.start_time, l.end_time, l.apply_time, l.apply_reason, l.attachment, l.leave_day,
                    p.name AS leave_name, e.emp_code, e.first_name, e.last_name, d.dept_name';

    private const FROM = ' FROM att_leave l
             JOIN workflow_workflowinstance w ON w.id = l.workflowinstance_ptr_id
             JOIN personnel_employee e ON e.id = w.employee_id
             LEFT JOIN personnel_department d ON d.id = e.department_id
             LEFT JOIN att_paycode p ON p.id = l.pay_code_id';

    /** @param list<array<string, mixed>> $requests */
    private function withStages(array $requests): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $r): int => $r['id'], $requests)));

        if ($ids === []) {
            return $requests;
        }

        // Integers only (cast above), so the list is safe in the statement.
        $rows = $this->q()->rows(
            'SELECT ni.workflow_instance_id, ni.node_name, ni.order_id, ni.approval_status, ni.approval_time, ni.approval_remark,
                    ni.active, e.first_name, e.last_name
               FROM workflow_nodeinstance ni
               LEFT JOIN personnel_employee e ON e.id = ni.approver_employee_id
              WHERE ni.workflow_instance_id IN (' . implode(',', $ids) . ')
              ORDER BY ni.workflow_instance_id, ni.order_id, ni.id'
        );
        $stages = [];

        foreach ($rows as $r) {
            $stages[(int) $r['workflow_instance_id']][] = [
                'name'     => self::text($r['node_name'] ?? null) ?? '',
                'order'    => (int) ($r['order_id'] ?? 0),
                'status'   => (int) ($r['approval_status'] ?? -1),
                'time'     => $this->time($r['approval_time'] ?? null),
                'remark'   => self::text($r['approval_remark'] ?? null, 500),
                'current'  => self::flag($r['active'] ?? false) && ($r['approval_time'] ?? null) === null,
                'approver' => self::name($r['first_name'] ?? null, $r['last_name'] ?? null),
            ];
        }

        // A finished request (approved, rejected, revoked) has no stage waiting any more, whatever
        // its stage rows say: ZKBioTime may leave a stage active when a request is decided as a whole.
        return array_map(static function (array $r) use ($stages): array {
            $list = $stages[$r['id']] ?? [];

            if (\in_array($r['status'], self::FINISHED, true)) {
                $list = array_map(static fn (array $s): array => ['current' => false] + (
                    $s['time'] === null && !\in_array($s['status'], [self::PENDING, ...self::FINISHED], true) ? ['status' => self::NOT_DECIDED] + $s : $s
                ), $list);
            }

            return $r + ['stages' => $list];
        }, $requests);
    }

    /**
     * The employee's punches on the days of the leave (1.3.20; 1.3.27: each with its device), in
     * the ZKBioTime server's time zone and in order. Only days with punches, at most PUNCH_DAYS
     * days and PUNCH_MAX punches a day per request. 'punches' is null when they could not be read
     * (the list is still shown).
     *
     * @param list<array<string, mixed>> $requests
     *
     * @return list<array<string, mixed>> each with 'punches' => list<array{date: string, time: string, device: string}>|null
     */
    private function withPunches(array $requests): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $r): int => $r['id'], $requests)));

        if ($ids === []) {
            return $requests;
        }

        try {
            // Integers only (cast in request()), so the list is safe in the statement. The device:
            // its name on the punch, else the device's name (iclock_terminal), else its serial number.
            $rows = $this->q()->rows(
                "SELECT w.id, to_char(t.punch_time AT TIME ZONE :tz1, 'YYYY-MM-DD HH24:MI') AS punch,
                        COALESCE(NULLIF(t.terminal_alias, ''), NULLIF(d.alias, ''), t.terminal_sn) AS device
                   FROM workflow_workflowinstance w
                   JOIN att_leave l ON l.workflowinstance_ptr_id = w.id
                   JOIN personnel_employee e ON e.id = w.employee_id
                   JOIN iclock_transaction t ON t.emp_code = e.emp_code
                    AND t.punch_time >= (date_trunc('day', l.start_time AT TIME ZONE :tz2) AT TIME ZONE :tz3)
                    AND t.punch_time < ((date_trunc('day', l.end_time AT TIME ZONE :tz4) + INTERVAL '1 day') AT TIME ZONE :tz5)
                   LEFT JOIN iclock_terminal d ON d.sn = t.terminal_sn
                  WHERE w.id IN (" . implode(',', $ids) . ')
                  ORDER BY w.id, t.punch_time',
                [':tz1' => $this->timezone, ':tz2' => $this->timezone, ':tz3' => $this->timezone, ':tz4' => $this->timezone, ':tz5' => $this->timezone]
            );
        } catch (DbException) {
            return array_map(static fn (array $r): array => $r + ['punches' => null], $requests);
        }

        $punches = [];
        $perDay  = [];

        foreach ($rows as $r) {
            $id     = (int) $r['id'];
            $date   = substr((string) $r['punch'], 0, 10);
            $time   = substr((string) $r['punch'], 11, 5);
            $device = self::text($r['device'] ?? null, 100) ?? '';

            if (!isset($perDay[$id][$date]) && \count($perDay[$id] ?? []) >= self::PUNCH_DAYS) {
                continue;
            }

            $perDay[$id][$date] ??= 0;
            $last                 = $punches[$id][\count($punches[$id] ?? []) - 1] ?? null;

            // Two punches in the same minute on the same device (a double press) count once.
            if ($perDay[$id][$date] < self::PUNCH_MAX && $last !== ['date' => $date, 'time' => $time, 'device' => $device]) {
                $punches[$id][] = ['date' => $date, 'time' => $time, 'device' => $device];
                $perDay[$id][$date]++;
            }
        }

        return array_map(static fn (array $r): array => $r + ['punches' => $punches[$r['id']] ?? []], $requests);
    }

    /** @param list<array<string, mixed>> $requests */
    private function unique(array $requests): array
    {
        $seen = [];

        return array_values(array_filter($requests, static function (array $r) use (&$seen): bool {
            if (isset($seen[$r['id']])) {
                return false;
            }

            return $seen[$r['id']] = true;
        }));
    }

    /** @param array<string, mixed> $r */
    private function request(array $r): array
    {
        $attachment = self::text($r['attachment'] ?? null, 255);

        return [
            'id'          => (int) $r['id'],
            'status'      => (int) ($r['approval_status'] ?? -1),
            'decided'     => $this->time($r['approval_time'] ?? null),
            'remark'      => self::text($r['approval_remark'] ?? null, 500),
            'from'        => $this->time($r['start_time'] ?? null),
            'to'          => $this->time($r['end_time'] ?? null),
            'applied'     => $this->time($r['apply_time'] ?? null),
            'reason'      => self::text($r['apply_reason'] ?? null, 500),
            // Only the file's name: ZKBioTime's own files stay on the ZKBioTime server.
            'attachment'  => $attachment !== null ? basename(str_replace('\\', '/', $attachment)) : null,
            // A PDF sent with Request Leave (1.3.21): the portal gives it (LeaveController::attachment()).
            'portal_file' => LeaveAttachment::stored($attachment) !== null,
            'days'        => is_numeric($r['leave_day'] ?? null) ? (float) $r['leave_day'] : null,
            'leave'       => self::text($r['leave_name'] ?? null) ?? '',
            'emp_code'    => self::text($r['emp_code'] ?? null) ?? '',
            'employee'    => self::name($r['first_name'] ?? null, $r['last_name'] ?? null) ?? (self::text($r['emp_code'] ?? null) ?? ''),
            'department'  => self::text($r['dept_name'] ?? null),
        ];
    }

    /** "Y-m-d H:i" in the ZKBioTime server's time zone; null when empty or unreadable. */
    private function time(mixed $value): ?string
    {
        if (!\is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($this->timezone))->format('Y-m-d H:i');
        } catch (\Exception) {
            return null;
        }
    }

    private static function name(mixed $first, mixed $last): ?string
    {
        $name = trim(implode(' ', array_filter([self::text($first), self::text($last)])));

        return $name === '' ? null : $name;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function text(mixed $value, int $max = 100): ?string
    {
        if (!\is_scalar($value)) {
            return null;
        }

        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function q(): Query
    {
        return $this->query ??= ($this->connect)();
    }
}
