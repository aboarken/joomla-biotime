<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\View\Leavesboard;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Administrator\Support\SourceException;
use BiotimePortal\Component\Biotime\Site\Model\LeavesboardModel;
use BiotimePortal\Component\Biotime\Site\View\PortalViewTrait;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;

/**
 * Leaves Dashboard (1.3.36): every employee's leave requests for the days chosen, as My Approvals
 * shows them (one row each, the details on a grey band under it). The menu item chooses the leave
 * types and whether approvers may approve and reject here.
 */
final class HtmlView extends BaseHtmlView
{
    use PortalViewTrait;

    /** @var list<array<string, mixed>> every request read (the cards count these) */
    public array $all = [];

    /** @var list<array<string, mixed>> the requests shown (the status chosen) */
    public array $requests = [];

    /** @var array<int, true> requests this user may decide now */
    public array $decidable = [];

    public string $from = '';

    public string $to = '';

    public string $status = '';

    public string $today = '';

    /** Why nothing can be shown ('' when it can): 'notgranted' or a database error kind. */
    public string $problem = '';

    public function display($tpl = null): void
    {
        /** @var LeavesboardModel $model */
        $model = $this->getModel();

        [$this->from, $this->to] = $model->range();
        $this->status = $model->statusFilter();
        $this->today  = $model->attendance()->today();

        try {
            $this->all = $model->requests($this->from, $this->to);
        } catch (DbException $e) {
            $this->problem = $e->getKind() === DbException::QUERY ? 'notgranted' : SourceException::kindOf($e);
            $model->logger()->warning('Leaves Dashboard: leave requests could not be read (' . $e->getKind() . ')');
        }

        $wanted         = LeavesboardModel::STATUSES[$this->status] ?? null;
        $this->requests = $wanted === null ? $this->all : array_values(array_filter($this->all, static fn (array $r): bool => (int) $r['status'] === $wanted));

        $this->preparePage($model, 'leavesboard', 'COM_BIOTIME_LEAVESBOARD_TITLE');
        $this->prepareLeaveActions($model);
        $this->leaveActions = $this->leaveActions && $model->allowsActions();
        $this->decidable    = $this->leaveActions && $this->problem === '' ? $model->decidable() : [];
        // The Leave ID opens the request's details (1.3.37).
        $this->getDocument()->getWebAssetManager()->useScript('com_biotime.leaves');
        $model->logPage('leavesboard', 'requests=' . \count($this->requests) . ' from=' . $this->from . ' to=' . $this->to);

        parent::display($tpl);
    }

    /** Requests read with this status. */
    public function count(int $status): int
    {
        return \count(array_filter($this->all, static fn (array $r): bool => (int) $r['status'] === $status));
    }

    /** Whether this user may approve or reject this request here now. */
    public function canDecide(array $request): bool
    {
        return (int) $request['status'] === LeaveReader::PENDING && isset($this->decidable[(int) $request['id']]);
    }

    /** This page with the filters, changed by $changes. */
    public function filterUrl(array $changes = []): string
    {
        $query = array_filter(array_merge([
            'from'   => $this->from,
            'to'     => $this->to,
            'status' => $this->status,
        ], $changes), static fn ($v): bool => $v !== '' && $v !== null);

        return $this->url('view=leavesboard' . ($query !== [] ? '&' . http_build_query($query) : ''));
    }
}
