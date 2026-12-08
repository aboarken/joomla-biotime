<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Audit\AuditLogInterface;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Support\SourceException;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

/**
 * Leave actions (1.3.19): Approve and Reject on My Approvals, Cancel on My Leaves. Only when the
 * administrator turned *Leave actions in the portal* on. Each action:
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

    /** The cached lists a leave action changes (LeavesModel, ApprovalsModel). */
    public const CACHED_LISTS = ['leaves:mine', 'leaves:waiting', 'leaves:decided'];

    public function approve(): void
    {
        $this->act('leave.approve', 'zkb.approvals.view', 'approvals');
    }

    public function reject(): void
    {
        $this->act('leave.reject', 'zkb.approvals.view', 'approvals');
    }

    public function cancel(): void
    {
        $this->act('leave.cancel', 'zkb.leaves.view', 'leaves');
    }

    private function act(string $action, string $permission, string $view): void
    {
        $this->noCache();

        if (!$this->requireLogin()) {
            return;
        }

        $back = $this->back($view);
        $this->setRedirect($back);

        if (!$this->checkToken('post', false)) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_EXPIRED'), 'warning');

            return;
        }

        $user = $this->app->getIdentity();

        if (!$user->authorise($permission, 'com_biotime')) {
            throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
        }

        $component = $this->biotime();

        if (!$component->getSettingsRepository()->load()->leaveActions()) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_OFF'), 'warning');

            return;
        }

        try {
            $identity = $this->currentIdentity();
        } catch (SourceException) {
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_FAILED'), 'error');

            return;
        }

        if (!$identity->isMatched()) {
            throw new NotAllowed(Text::_('COM_BIOTIME_UNMATCHED'), 403);
        }

        $requestId = $this->input->post->getInt('id', 0);
        $remark    = $this->input->post->getString('remark', '');
        $userId    = (int) $user->id;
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
            $this->forgetLists();

            return;
        } catch (DbException $e) {
            $audit->record($userId, $action, AuditLogInterface::RESULT_ERROR, 'request ' . $requestId . ': ' . $e->getKind() . ($e->sqlState() !== '' ? ' ' . $e->sqlState() : ''));
            $component->getLogger()->warning('Leave action ' . $action . ' failed for request ' . $requestId . ' (' . $e->getKind() . ($e->sqlState() !== '' ? ', SQLSTATE ' . $e->sqlState() : '') . ')');
            $this->setMessage(Text::_('COM_BIOTIME_LEAVE_ACTION_FAILED'), 'error');

            return;
        }

        $audit->record($userId, $action, AuditLogInterface::RESULT_OK, 'request ' . $requestId . ': ' . $outcome);
        $component->getLogger()->info('Leave action ' . $action . ', Joomla user ' . $userId . ': request ' . $requestId . ' ' . $outcome);
        $this->forgetLists();
        $this->setMessage(Text::_('COM_BIOTIME_LEAVE_DONE_' . strtoupper($outcome)), 'success');
    }

    /** Everyone's My Leaves and My Approvals are read again: the request's employee and its next approvers too. */
    private function forgetLists(): void
    {
        $cache = $this->biotime()->getUserCache();

        foreach (self::CACHED_LISTS as $key) {
            $cache->forgetForAll($key);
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
}
