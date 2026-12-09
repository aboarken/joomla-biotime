<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Database\DbException;

/**
 * My Leaves (1.1.0): the logged-in employee's own leave requests in ZKBioTime, read only. The
 * employee is the server-side mapping; nothing in the request chooses whose requests are read.
 */
final class LeavesModel extends PortalModel
{
    /** The session key of a refused request's form (Request Leave, 1.3.20). */
    public const REQUEST_FORM_STATE = 'com_biotime.leave_request';

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function requests(): array
    {
        return $this->withKeptAttachments($this->cachedList('leaves2:mine', fn (): array => $this->biotime()->getLeaveReader()->requestsOf((int) $this->identity()->employeeId())));
    }

    /**
     * The leave types (ZKBioTime pay codes of the leave kind) for Request Leave (1.3.20). The same
     * for everyone; cached with the employee's other lists. 1.3.21: only those ticked in
     * Integration Settings (Leave types in Request Leave), every one when none is.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws DbException
     */
    public function leaveTypes(): array
    {
        $settings = $this->settings();
        $types    = $this->cachedList('leaves:types', fn (): array => $this->biotime()->getLeaveReader()->leaveTypes());

        return array_values(array_filter($types, static fn (array $t): bool => $settings->offersLeaveType((int) $t['id'])));
    }

    /**
     * What the employee typed in a request that was refused (LeaveController::request()), once:
     * the form shows it again so nothing has to be typed twice.
     *
     * @return array<string, string>
     */
    public function takeRequestForm(): array
    {
        $app  = \Joomla\CMS\Factory::getApplication();
        $form = $app->getUserState(self::REQUEST_FORM_STATE, []);
        $app->setUserState(self::REQUEST_FORM_STATE, null);

        return \is_array($form) ? array_map('strval', array_filter($form, 'is_scalar')) : [];
    }
}
