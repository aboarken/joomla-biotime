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
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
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
        return $this->ownMenuItem()?->getParams() ?? new Registry();
    }

    /** The Leaves Dashboard menu item this page was opened from, if any. */
    private function ownMenuItem(): ?object
    {
        $item = Factory::getApplication()->getMenu()->getActive();

        return $item !== null && self::isBoardItem($item) ? $item : null;
    }

    private static function isBoardItem(object $item): bool
    {
        return ($item->query['option'] ?? '') === 'com_biotime' && ($item->query['view'] ?? '') === 'leavesboard';
    }

    /**
     * The leave types of every Leaves Dashboard menu item this user may open (Joomla lists only
     * the items of the user's access levels): what the user may see of other employees' requests
     * outside the page itself, e.g. an attachment (1.3.50).
     *
     * @return list<int>|null null: no such menu item; empty: every leave type
     */
    public static function typesOfMenuItems(): ?array
    {
        $types = null;

        foreach ((array) Factory::getApplication()->getMenu()->getItems('component', 'com_biotime') as $item) {
            if (!self::isBoardItem($item)) {
                continue;
            }

            $value = $item->getParams()->get('leave_types', []);
            $own   = \BiotimePortal\Component\Biotime\Administrator\Settings\Settings::parseIds(\is_array($value) || \is_string($value) ? $value : []);

            if ($own === []) {
                return [];
            }

            $types = array_values(array_unique(array_merge($types ?? [], $own)));
        }

        return $types;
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
        // Everyone's requests: checked here too, whatever led to this model (1.3.50).
        $this->identity();

        // Only from a Leaves Dashboard menu item, whose options say which leave types are shown:
        // without one (the bare address) the page would show every type.
        if (!Factory::getApplication()->getIdentity()?->authorise('zkb.leavesboard.view', 'com_biotime') || $this->ownMenuItem() === null) {
            throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
        }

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
