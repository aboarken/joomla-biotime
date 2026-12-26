<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Attendance\AttendanceService;
use BiotimePortal\Component\Biotime\Administrator\Attendance\DateRange;
use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAttachment;
use BiotimePortal\Component\Biotime\Administrator\Audit\AuditLogInterface;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveRequest;
use BiotimePortal\Component\Biotime\Administrator\Identity\Identity;
use BiotimePortal\Component\Biotime\Administrator\Support\SourceException;
use BiotimePortal\Component\Biotime\Site\Model\LeavesboardModel;
use BiotimePortal\Component\Biotime\Site\Model\LeavesModel;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Exception\RouteNotFoundException;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

/**
 * Leave actions (1.3.19): Approve and Reject on My Approvals, Cancel on My Leaves. Only when the
 * administrator turned *Leave actions in the portal* on. Request Leave (1.3.20) on My Leaves,
 * when *Request Leave in the portal* is on, see request(). Each action:
 *  1. POST with the form token, by a logged-in user with the page's Joomla permission;
 *  2. the employee is the server-side mapping (never from the form): only the request's id and
 *     the remark come from the form;
 *  3. LeaveWriter checks again inside one transaction that the request is still pending and that
 *     this employee approves its current stage (or, to cancel, that it is their own);
 *  4. recorded in the audit log (the request id and the outcome; no names) and limited per hour;
 *  5. the lists it changed are read again by everyone (cache cleared), then back to the page.
 */
final class LeaveController extends BaseController
{
    use IdentityGuardTrait;

    /** Actions per user and hour (each one that reached ZKBioTime's database counts). */
    public const PER_HOUR = 60;

    /** Leave requests per user and hour (1.3.20). */
    public const REQUESTS_PER_HOUR = 10;

    /**
     * The cached lists a leave action changes (LeavesModel, ApprovalsModel). "leaves3" (1.3.27): the
     * punches now carry their device, so lists cached by earlier versions are never read.
     */
    public const CACHED_LISTS = ['leaves3:mine', 'leaves3:waiting', 'leaves3:decided'];

    /**
     * No page is shown from here (1.3.50). Joomla gives every controller a display task, also as
     * the task for a name it does not know: task=leave.display (or leave.anything) would show a
     * page without DisplayController's checks (login, page permission, report token).
     */
    public function display($cachable = false, $urlparams = [])
    {
        throw new RouteNotFoundException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
    }

    public function approve(): void
    {
        $this->act('leave.approve', ['zkb.approvals.view', 'zkb.leavesboard.view'], 'approvals');
    }

    public function reject(): void
    {
        $this->act('leave.reject', ['zkb.approvals.view', 'zkb.leavesboard.view'], 'approvals');
    }

    public function cancel(): void
    {
        $this->act('leave.cancel', 'zkb.leaves.view', 'leaves');
    }

    /**
     * Request Leave (1.3.20): the employee's own leave request, added in ZKBioTime with the stages
     * of the leave workflow that applies. Only when the administrator turned *Request Leave in the
     * portal* on. The employee is the server-side mapping; the form only sends the leave type, the
     * dates (and times for part of a day) and the reason.
     */
    public function request(): void
    {
        $action = 'leave.request';
        $guard  = $this->guard('zkb.leaves.view', 'leaves', static fn ($settings): bool => $settings->leaveRequests(), 'COM_BIOTIME_LEAVE_REQUEST_OFF');

        if ($guard === null) {
            return;
        }

        [$userId, $component, $identity] = $guard;
        $audit   = $component->getAuditLog();
        $post    = $this->input->post;
        $service = $component->getAttendanceService();
        // Whole days (From and To date) or a specific time (one date, From and To time), 1.3.21.
        $span    = $post->getCmd('span', 'days') === 'time' ? 'time' : 'days';
        $typed   = [
            'span'      => $span,
            'pay_code'  => (string) $post->getInt('pay_code', 0),
            'from'      => mb_substr($post->getString('from', ''), 0, 10),
            'to'        => $span === 'days' ? mb_substr($post->getString('to', ''), 0, 10) : '',
            'from_time' => $span === 'time' ? mb_substr($post->getString('from_time', ''), 0, 5) : '',
            'to_time'   => $span === 'time' ? mb_substr($post->getString('to_time', ''), 0, 5) : '',
            'reason'    => mb_substr($post->getString('reason', ''), 0, LeaveRequest::REASON_MAX),
        ];
        // Shown again on the form if the request is refused; cleared once it is added.
        $this->app->setUserState(LeavesModel::REQUEST_FORM_STATE, $typed);

        try {
            // A specific time needs both times; whole days are 00:00 to 23:59 (no times).
            if ($span === 'time' && ($typed['from_time'] === '' || $typed['to_time'] === '')) {
                throw new LeaveActionException(LeaveActionException::REQUIRED);
            }

            // Only a leave type the administrator offers (1.3.21, Integration Settings).
            if ((int) $typed['pay_code'] > 0 && !$component->getSettingsRepository()->load()->offersLeaveType((int) $typed['pay_code'])) {
                throw new LeaveActionException(LeaveActionException::BAD_TYPE);
            }

            $leave = LeaveRequest::from(
                (int) $typed['pay_code'],
                $typed['from'],
                // A specific time is on one date: To is From.
                $span === 'time' ? $typed['from'] : $typed['to'],
                $typed['from_time'],
                $typed['to_time'],
                $typed['reason'],
                $service->serverZone(),
                $service->weekendDays(),
                $service->today(),
                // Weekend weekdays the employee's own shift works (1.3.45, e.g. Saturday staff).
                // Read only for dates a request may have (1.3.50), never for any year typed.
                self::withinRequestWindow($typed['from'], $span === 'time' ? $typed['from'] : $typed['to'], $service->today())
                    ? self::workingWeekendDates($service, $identity, $typed['from'], $span === 'time' ? $typed['from'] : $typed['to'])
                    : []
            );
        } catch (LeaveActionException $e) {
            // Nothing was sent to ZKBioTime: not counted, not recorded.
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_' . strtoupper($e->getKind())), 'warning');

            return;
        }

        // The PDF attached (optional, 1.3.21): checked before anything is sent.
        try {
            $file = $this->input->files->get('attachment', [], 'raw');
            // Its name ends with the date and time it was sent (1.3.22), in the ZKBioTime server's time zone.
            $pdf  = LeaveAttachment::fromUpload(\is_array($file) ? $file : [], new \DateTimeImmutable('now', $service->serverZone()));
        } catch (LeaveActionException $e) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_' . strtoupper($e->getKind())), 'warning');

            return;
        }

        if (!$component->getRateLimiter()->allow($userId, $action, self::REQUESTS_PER_HOUR)) {
            $audit->record($userId, $action, AuditLogInterface::RESULT_DENIED, 'hourly limit');
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_LIMIT'), 'warning');

            return;
        }

        $settings = $component->getSettingsRepository()->load();
        // In a subfolder nobody can guess (1.3.51); files of earlier versions are moved there.
        $base     = JPATH_ROOT . '/' . $settings->attachmentFolder();
        $folder   = LeaveAttachment::vault($base, (string) $this->app->get('secret', ''));
        $attached = '';

        if ($pdf !== null) {
            try {
                LeaveAttachment::prepare($base);
                LeaveAttachment::adopt($base, $folder);
                $attached = $pdf->store($folder);
            } catch (\RuntimeException $e) {
                $audit->record($userId, $action, AuditLogInterface::RESULT_ERROR, 'attachment not saved');
                $component->getLogger()->warning('Leave request: the attachment could not be saved in the attachments folder (' . $e->getMessage() . ')');
                $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ATTACHMENT_NOT_SAVED'), 'error');

                return;
            }
        }

        try {
            // The file's name goes to ZKBioTime only when Integration Settings asks for it (1.3.26).
            $added = $component->getLeaveWriter()->submit((int) $identity->employeeId(), $leave, $settings->attachmentToZkbiotime() ? $attached : '');
        } catch (LeaveActionException $e) {
            LeaveAttachment::remove($folder, $attached);
            $audit->record($userId, $action, AuditLogInterface::RESULT_DENIED, $e->getKind());
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_' . strtoupper($e->getKind())), 'warning');

            return;
        } catch (DbException $e) {
            LeaveAttachment::remove($folder, $attached);
            $audit->record($userId, $action, AuditLogInterface::RESULT_ERROR, $e->getKind() . ($e->sqlState() !== '' ? ' ' . $e->sqlState() : ''));
            $component->getLogger()->warning('Leave request failed (' . $e->getKind() . ($e->sqlState() !== '' ? ', SQLSTATE ' . $e->sqlState() : '') . ')');
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_FAILED'), 'error');

            return;
        }

        // The portal always keeps which request the file belongs to (1.3.26).
        if ($attached !== '') {
            try {
                $component->getLeaveAttachmentStore()->add($added['id'], $attached, (int) $identity->employeeId());
            } catch (\RuntimeException $e) {
                $component->getLogger()->warning('Leave request ' . $added['id'] . ': the attachment could not be recorded (' . $e::class . ')');
            }
        }

        $this->app->setUserState(LeavesModel::REQUEST_FORM_STATE, null);
        $outcome = 'request ' . $added['id'] . ': requested, ' . $added['stages'] . ' stage(s)' . ($attached !== '' ? ', with attachment' : '');
        $audit->record($userId, $action, AuditLogInterface::RESULT_OK, $outcome);
        $component->getLogger()->info('Leave action ' . $action . ', Joomla user ' . $userId . ': ' . $outcome);
        $this->forgetLists(0, $identity->empCode());
        $this->setMessage(Text::_($added['stages'] > 0 ? 'COM_BIOTIME_LEAVE_DONE_REQUESTED' : 'COM_BIOTIME_LEAVE_DONE_REQUESTED_NO_STAGE'), 'success');
    }

    /**
     * A request's PDF attachment (1.3.21), as a download: only to the employee who sent it and its
     * approvers (LeaveReader::attachmentFor()), from the attachments folder, which the web cannot
     * open itself. Recorded in the audit log (the request id; no names).
     */
    public function attachment(): void
    {
        $this->noCache();

        if (!$this->requireLogin()) {
            return;
        }

        $user = $this->app->getIdentity();

        $board = $user->authorise('zkb.leavesboard.view', 'com_biotime');

        if (!$user->authorise('zkb.leaves.view', 'com_biotime') && !$user->authorise('zkb.approvals.view', 'com_biotime') && !$board) {
            throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
        }

        $component = $this->biotime();
        $requestId = $this->input->getInt('id', 0);

        try {
            $identity = $this->currentIdentity();
        } catch (SourceException) {
            throw new \RuntimeException(Text::_('COM_BIOTIME_LEAVE_ATTACHMENT_MISSING'), 404);
        }

        if (!$identity->isMatched()) {
            throw new NotAllowed(Text::_('COM_BIOTIME_UNMATCHED'), 403);
        }

        try {
            $kept = $requestId > 0 ? $component->getLeaveAttachmentStore()->get($requestId) : null;
            $name = $requestId > 0 ? $component->getLeaveReader()->attachmentFor($requestId, (int) $identity->employeeId(), $kept) : null;

            // Leaves Dashboard (1.3.36): its users see every employee's requests and attachments.
            // Only of the leave types their Leaves Dashboard menu items show (1.3.50).
            $types = $name === null && $board && $requestId > 0 ? LeavesboardModel::typesOfMenuItems() : null;

            if ($types !== null) {
                $name = $component->getLeaveReader()->attachmentOfRequest($requestId, $kept, $types);
            }
        } catch (DbException | \RuntimeException) {
            $name = null;
        }

        $base = JPATH_ROOT . '/' . $component->getSettingsRepository()->load()->attachmentFolder();
        $path = $name !== null ? LeaveAttachment::vault($base, (string) $this->app->get('secret', '')) . '/' . $name : '';

        // A file kept by an earlier version (until 1.3.50, in the folder itself).
        if ($name !== null && !is_file($path) && is_file($base . '/' . $name)) {
            try {
                LeaveAttachment::adopt($base, \dirname($path));
            } catch (\RuntimeException) {
                // Served from where it is.
            }

            $path = is_file($path) ? $path : $base . '/' . $name;
        }

        if ($name === null || !is_file($path)) {
            // The same answer whether there is no such file or it is someone else's.
            throw new \RuntimeException(Text::_('COM_BIOTIME_LEAVE_ATTACHMENT_MISSING'), 404);
        }

        $component->getAuditLog()->record((int) $user->id, 'leave.attachment', AuditLogInterface::RESULT_OK, 'request ' . $requestId);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $this->app->setHeader('Content-Type', 'application/pdf', true);
        $this->app->setHeader('Content-Length', (string) filesize($path), true);
        $this->app->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"', true);
        $this->app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $this->app->setHeader('Content-Security-Policy', "default-src 'none'; sandbox", true);
        $this->app->sendHeaders();
        readfile($path);
        $this->app->close();
    }

    /** Whether From – To (as typed) are dates within the days a leave request may have. */
    private static function withinRequestWindow(string $from, string $to, string $today): bool
    {
        $first = DateRange::parse($from);
        $last  = DateRange::parse($to);

        if ($first === null || $last === null || $last < $first) {
            return false;
        }

        $now = new \DateTimeImmutable($today);

        return $first >= $now->modify('-' . LeaveRequest::PAST_DAYS . ' days')->format('Y-m-d') && $last <= $now->modify('+' . LeaveRequest::FUTURE_DAYS . ' days')->format('Y-m-d');
    }

    /** @param string|list<string> $permission any one of them */
    private function act(string $action, string|array $permission, string $view): void
    {
        $guard = $this->guard($permission, $view, static fn ($settings): bool => $settings->leaveActions(), 'COM_BIOTIME_LEAVE_ACTION_OFF');

        if ($guard === null) {
            return;
        }

        [$userId, $component, $identity] = $guard;

        $requestId = $this->input->post->getInt('id', 0);
        $remark    = $this->input->post->getString('remark', '');
        $audit     = $component->getAuditLog();

        if ($requestId <= 0) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_NOT_FOUND'), 'warning');

            return;
        }

        if (!$component->getRateLimiter()->allow($userId, $action, self::PER_HOUR)) {
            $audit->record($userId, $action, AuditLogInterface::RESULT_DENIED, 'request ' . $requestId . ': hourly limit');
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_LIMIT'), 'warning');

            return;
        }

        $writer   = $component->getLeaveWriter();
        $employee = (int) $identity->employeeId();

        try {
            $outcome = match ($action) {
                'leave.approve' => $writer->decide($requestId, $employee, $identity->empCode(), true, $remark),
                'leave.reject'  => $writer->decide($requestId, $employee, $identity->empCode(), false, $remark),
                default         => $writer->cancel($requestId, $employee, $identity->empCode(), $remark),
            };
        } catch (LeaveActionException $e) {
            // Refused before anything changed (no longer pending, not their stage, …): not counted.
            $audit->record($userId, $action, AuditLogInterface::RESULT_DENIED, 'request ' . $requestId . ': ' . $e->getKind());
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_' . strtoupper($e->getKind())), 'warning');
            $this->forgetLists($requestId);

            return;
        } catch (DbException $e) {
            $audit->record($userId, $action, AuditLogInterface::RESULT_ERROR, 'request ' . $requestId . ': ' . $e->getKind() . ($e->sqlState() !== '' ? ' ' . $e->sqlState() : ''));
            $component->getLogger()->warning('Leave action ' . $action . ' failed for request ' . $requestId . ' (' . $e->getKind() . ($e->sqlState() !== '' ? ', SQLSTATE ' . $e->sqlState() : '') . ')');
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_FAILED'), 'error');

            return;
        }

        $audit->record($userId, $action, AuditLogInterface::RESULT_OK, 'request ' . $requestId . ': ' . $outcome);
        $component->getLogger()->info('Leave action ' . $action . ', Joomla user ' . $userId . ': request ' . $requestId . ' ' . $outcome);
        $this->forgetLists($requestId);
        $this->setMessage(Text::_('COM_BIOTIME_LEAVE_DONE_' . strtoupper($outcome)), 'success');
    }

    /**
     * The checks every leave action starts with: logged in, the form token, the page's Joomla
     * permission, the administrator's setting and a matched employee. Sets the redirect back to
     * the page; null (with a message) when the action must stop.
     *
     * @param \Closure(\BiotimePortal\Component\Biotime\Administrator\Settings\Settings): bool $enabled
     *
     * @return array{0: int, 1: \BiotimePortal\Component\Biotime\Administrator\Extension\BiotimeComponent, 2: \BiotimePortal\Component\Biotime\Administrator\Identity\Identity}|null
     */
    private function guard(string|array $permission, string $view, \Closure $enabled, string $offMessage): ?array
    {
        $this->noCache();

        if (!$this->requireLogin()) {
            return null;
        }

        $this->setRedirect($this->back($view));

        if (!$this->checkToken('post', false)) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_EXPIRED'), 'warning');

            return null;
        }

        $user = $this->app->getIdentity();

        // Any one of the permissions (1.3.36: Approve and Reject also from the Leaves Dashboard).
        if (array_filter((array) $permission, static fn (string $p): bool => $user->authorise($p, 'com_biotime')) === []) {
            throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
        }

        $component = $this->biotime();

        if (!$enabled($component->getSettingsRepository()->load())) {
            $this->setMessage(Text::_($offMessage), 'warning');

            return null;
        }

        try {
            $identity = $this->currentIdentity();
        } catch (SourceException) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_FAILED'), 'error');

            return null;
        }

        if (!$identity->isMatched()) {
            throw new NotAllowed(Text::_('COM_BIOTIME_UNMATCHED'), 403);
        }

        return [(int) $user->id, $component, $identity];
    }

    /** Everyone's My Leaves and My Approvals are read again: the request's employee and its next approvers too. */
    private function forgetLists(int $requestId = 0, ?string $empCode = null): void
    {
        $cache = $this->biotime()->getUserCache();

        foreach (self::CACHED_LISTS as $key) {
            $cache->forgetForAll($key);
        }

        // The months of the employee the request belongs to (1.3.51): a day with a leave request
        // has no Early or Late Overtime, also in a month kept for a day.
        try {
            $empCode ??= $requestId > 0 ? $this->biotime()->getLeaveReader()->ownerCode($requestId) : null;
        } catch (DbException) {
            $empCode = null;
        }

        if ($empCode !== null && $empCode !== '') {
            $cache->forgetEmployee($empCode);
        }
    }

    /**
     * The page the form was sent from (its "return" field, a path on this site), else the page of
     * the view. Never another site: only a path starting with a single "/".
     */
    private function back(string $view): string
    {
        $return = base64_decode($this->input->post->getBase64('return', ''), true);

        if (\is_string($return) && preg_match('~^/(?![/\\\\])[^\s]*$~', $return) === 1 && Uri::isInternal($return)) {
            return $return;
        }

        return Route::_('index.php?option=com_biotime&view=' . $view, false);
    }

    /**
     * The requested dates that are weekend weekdays but working days of the employee's shift.
     *
     * @return list<string>
     */
    private static function workingWeekendDates(AttendanceService $service, Identity $identity, string $from, string $to): array
    {
        // As LeaveRequest reads them (dd-mm-yyyy or yyyy-mm-dd).
        $start = DateRange::parse($from);
        $end   = DateRange::parse($to);

        if ($start === null || $end === null) {
            return [];
        }

        $zone = $service->serverZone();

        return $service->workingWeekendDates($identity, new \DateTimeImmutable($start, $zone), new \DateTimeImmutable($end, $zone));
    }
}
