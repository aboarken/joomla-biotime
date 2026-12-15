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
 * My Approvals (1.1.0): the leave requests waiting at a stage the logged-in employee approves in
 * ZKBioTime (by their ZKBioTime approver role, or sent to them), and the stages they decided.
 * Read only: requests are approved in ZKBioTime.
 */
final class ApprovalsModel extends PortalModel
{
    /**
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function waiting(): array
    {
        // Other employees' requests, by the approver's ZKBioTime role. 1.3.28: like the other pages,
        // the last list opens at once and the page then updates itself with the current one (until
        // 1.3.27 never an older copy). Approve and Reject always check the role as it is now.
        return $this->withKeptAttachments($this->cachedList('leaves3:waiting', fn (): array => $this->biotime()->getLeaveReader()->waitingFor((int) $this->identity()->employeeId())));
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function decided(): array
    {
        return $this->withKeptAttachments($this->cachedList('leaves3:decided', fn (): array => $this->biotime()->getLeaveReader()->decidedBy((int) $this->identity()->employeeId())));
    }
}
