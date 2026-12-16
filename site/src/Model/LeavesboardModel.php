<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Attendance\DateRange;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use Joomla\CMS\Factory;
use Joomla\Registry\Registry;

/**
 * Leaves Dashboard (1.3.36): every employee's leave requests in ZKBioTime for the days chosen, for
 * the users given the Joomla permission zkb.leavesboard.view. The menu item chooses the leave types
 * shown (none: every type) and whether approvers may approve and reject from the page; whether
 * someone may decide a request is always ZKBioTime's approval workflow (LeaveWriter::decide()).
 */
final class LeavesboardModel extends PortalModel
{
    /** The request statuses the page can filter by. */
    public const STATUSES = [
        'pending'  => LeaveReader::PENDING,
        'approved' => LeaveReader::APPROVED,
        'rejected' => LeaveReader::REJECTED,
        'revoked'  => LeaveReader::REVOKED,
    ];

    /** The longest period one page reads. */
    public const MAX_DAYS = 366;

    /** The menu item's options (the page's own menu item; empty for any other). */
    public function menuParams(): Registry
    {
        $item = Factory::getApplication()->getMenu()->getActive();

        if ($item !== null && ($item->query['option'] ?? '') === 'com_biotime' && ($item->query['view'] ?? '') === 'leavesboard') {
            return $item->getParams();
        }

        return new Registry();
    }

    /**
     * The leave types the menu item shows (ZKBioTime pay code ids); empty: every leave type.
     *
     * @return list<int>
     */
    public function leaveTypeFilter(): array
    {
        $value = $this->menuParams()->get('leave_types', []);

        return \BiotimePortal\Component\Biotime\Administrator\Settings\Settings::parseIds(\is_array($value) || \is_string($value) ? $value : []);
    }

    /**
     * Whether approvers may approve and reject from this page: the menu item's option and the
     * administrator's Leave actions setting.
     */
    public function allowsActions(): bool
    {
        return (string) $this->menuParams()->get('allow_actions', '0') === '1' && $this->settings()->leaveActions();
    }

    /**
     * From – To (?from=&to=), any days (also ahead); by default this month and the next. At most
     * MAX_DAYS days.
     *
     * @return array{0: string, 1: string}
     */
    public function range(): array
    {
        $input = Factory::getApplication()->getInput();
        $today = new \DateTimeImmutable($this->attendance()->today());
        $from  = DateRange::parse($input->getString('from', '')) ?? $today->modify('first day of this month')->format('Y-m-d');
        $to    = DateRange::parse($input->getString('to', '')) ?? $today->modify('last day of next month')->format('Y-m-d');

        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $max = (new \DateTimeImmutable($from))->modify('+' . (self::MAX_DAYS - 1) . ' days')->format('Y-m-d');

        return [$from, min($to, $max)];
    }

    /** The status chosen (?status=), '' for every status. */
    public function statusFilter(): string
    {
        $status = Factory::getApplication()->getInput()->getCmd('status', '');

        return isset(self::STATUSES[$status]) ? $status : '';
    }

    /**
     * The requests to show: the menu item's leave types, touching From – To, read from ZKBioTime
     * each time (never an older copy: the page is about everyone's current requests).
     *
     * @return list<array<string, mixed>>
     *
     * @throws DbException
     */
    public function requests(string $from, string $to): array
    {
        return $this->withKeptAttachments($this->biotime()->getLeaveReader()->allRequests($this->leaveTypeFilter(), $from, $to));
    }

    /**
     * The requests this user may decide now (waiting at a stage of theirs in ZKBioTime), by id;
     * none unless the page allows actions.
     *
     * @return array<int, true>
     */
    public function decidable(): array
    {
        if (!$this->allowsActions()) {
            return [];
        }

        try {
            $waiting = $this->biotime()->getLeaveReader()->waitingFor((int) $this->identity()->employeeId());
        } catch (DbException $e) {
            $this->logger()->warning('Leaves Dashboard: the requests waiting for this approver could not be read (' . $e->getKind() . ')');

            return [];
        }

        return array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $waiting), true);
    }
}
