<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Audit\AuditLogInterface;
use BiotimePortal\Component\Biotime\Administrator\Cache\UserCacheInterface;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveWriter;

/**
 * Integration Settings, "Revoke unanswered leave requests" (1.3.26): pending requests with no
 * approval action for the days chosen are revoked in ZKBioTime, written in the audit log, and
 * the lists and months that showed them are read again. One place (1.3.52) for the scheduled
 * task (plg_task_biotime) and for the portal's page loads, which do it while no task is set up.
 */
final class UnansweredLeaves
{
    /**
     * The cached lists a leave action changes (LeavesModel, ApprovalsModel). "leaves3" (1.3.27): the
     * punches now carry their device, so lists cached by earlier versions are never read.
     */
    public const CACHED_LISTS = ['leaves3:mine', 'leaves3:waiting', 'leaves3:decided'];

    public function __construct(
        private readonly LeaveWriter $writer,
        private readonly LeaveReader $reader,
        private readonly AuditLogInterface $audit,
        private readonly UserCacheInterface $cache,
    ) {
    }

    /**
     * @param int    $days    0: switched off, nothing is done
     * @param string $remark  written on each request revoked
     * @param int    $actorId the Joomla user whose page load did it; 0 for the scheduled task
     *
     * @return list<int> the requests revoked
     *
     * @throws LeaveActionException when the database user may not write (no UPDATE grant)
     * @throws DbException
     */
    public function revoke(int $days, string $remark, int $actorId = 0): array
    {
        if ($days < 1) {
            return [];
        }

        $revoked = $this->writer->revokeUnanswered($days, 'portal', $remark);

        if ($revoked === []) {
            return [];
        }

        foreach ($revoked as $id) {
            $this->audit->record(0, 'leave.autorevoke', AuditLogInterface::RESULT_OK, 'request ' . $id . ': revoked, no approval action for ' . $days . ' day(s)', $actorId);
        }

        foreach (self::CACHED_LISTS as $key) {
            $this->cache->forgetForAll($key);
        }

        // Their employees' months are read again (1.3.51): the days are no longer leave.
        foreach ($revoked as $id) {
            try {
                $code = $this->reader->ownerCode($id);
            } catch (DbException) {
                $code = null;
            }

            if ($code !== null && $code !== '') {
                $this->cache->forgetEmployee($code);
            }
        }

        return $revoked;
    }
}
