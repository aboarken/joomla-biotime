<?php

/**
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Attendance\AttendanceService;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Site\View\Ui;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;

/** @var \BiotimePortal\Component\Biotime\Site\View\Leavesboard\HtmlView $this */

/*
 * Leaves Dashboard (1.3.36): cards (requests, pending, approved, rejected, revoked; each filters
 * the list), From – To and Status, then every employee's requests: one row each (Leave ID,
 * employee, leave type, From, To, Duration, approval stages, status; 1.3.37: the Leave ID opens
 * the details on a grey band under it); Approve and Reject under a request this user may decide, when the menu item
 * allows it.
 */

$f   = $this->f;
$e   = fn (?string $text): string => $this->escape((string) $text);
$at  = static fn (?string $t): string => $t === null ? '—' : $f->date(substr($t, 0, 10)) . ' ' . $f->time(substr($t, 11, 5) . ':00');
$who = fn (array $r): string => $e($r['employee']) . '<span class="bt-sub">' . $e(implode(' · ', array_filter([$r['emp_code'], $r['department']]))) . '</span>';

$statuses = [
    ''         => Text::_('COM_BIOTIME_LEAVESBOARD_ALL'),
    'pending'  => Text::_('COM_BIOTIME_LEAVE_STATUS_PENDING'),
    'approved' => Text::_('COM_BIOTIME_LEAVE_STATUS_APPROVED'),
    'rejected' => Text::_('COM_BIOTIME_LEAVE_STATUS_REJECTED'),
    'revoked'  => Text::_('COM_BIOTIME_LEAVE_STATUS_REVOKED'),
];
$statusSelect = '<select class="bt-input" id="bt-status" name="status">';

foreach ($statuses as $value => $label) {
    $statusSelect .= '<option value="' . $value . '"' . ($value === $this->status ? ' selected' : '') . '>' . $e($label) . '</option>';
}

$statusSelect .= '</select>';

$dateInput = fn (string $id, string $name, string $value): string => '<input class="bt-input" type="text" id="' . $id . '" name="' . $name . '" autocomplete="off" maxlength="10" data-bt-datepicker'
    . ' pattern="\d{1,2}-\d{1,2}-\d{4}" placeholder="' . $e(Text::_('COM_BIOTIME_DATE_HINT')) . '"'
    . ' data-months="' . $e(implode(',', array_map([$f, 'monthName'], range(1, 12)))) . '"'
    . ' data-days="' . $e(implode(',', array_map(static fn (int $d): string => $f->weekday($d, true), range(1, 7)))) . '"'
    . ' data-month="' . (new DateTimeImmutable($value))->format('m-Y') . '"'
    . ' data-min="01-01-' . AttendanceService::FIRST_YEAR . '"'
    . ' data-labels="' . $e((string) json_encode([
        'choose' => Text::_('COM_BIOTIME_DATE_CHOOSE'),
        'prev'   => Text::_('COM_BIOTIME_PREV_MONTH'),
        'next'   => Text::_('COM_BIOTIME_NEXT_MONTH'),
        'today'  => Text::_('COM_BIOTIME_DATE_TODAY'),
        'clear'  => Text::_('COM_BIOTIME_DATE_CLEAR'),
    ])) . '"'
    . ' value="' . $e((new DateTimeImmutable($value))->format('d-m-Y')) . '">';

// Cards: [label, count, tone, status filter]; '' = every status.
$cards = [
    [Text::_('COM_BIOTIME_LEAVES_CARD_REQUESTS'), count($this->all), 'blue', ''],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_PENDING'), $this->count(LeaveReader::PENDING), 'amber', 'pending'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_APPROVED'), $this->count(LeaveReader::APPROVED), 'green', 'approved'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_REJECTED'), $this->count(LeaveReader::REJECTED), 'red', 'rejected'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_REVOKED'), $this->count(LeaveReader::REVOKED), 'ink', 'revoked'],
];
?>
<div class="com-biotime biotime-leavesboard" data-bt-root="leavesboard">
    <div class="bt-head">
        <?php if ($this->showPageHeading) : ?>
            <h1 class="h2"><?php echo $e($this->pageHeading); ?></h1>
        <?php else : ?>
            <span></span>
        <?php endif; ?>
    </div>

    <?php echo LayoutHelper::render('biotime.toolbar', [
        'view'   => 'leavesboard',
        'f'      => $f,
        'fields' => [
            ['id' => 'bt-from', 'label' => Text::_('COM_BIOTIME_DATE_FROM'), 'html' => $dateInput('bt-from', 'from', $this->from)],
            ['id' => 'bt-to', 'label' => Text::_('COM_BIOTIME_DATE_TO'), 'html' => $dateInput('bt-to', 'to', $this->to)],
            ['id' => 'bt-status', 'label' => Text::_('COM_BIOTIME_COL_STATUS'), 'html' => $statusSelect],
        ],
    ]); ?>

    <?php if ($this->problem !== '') : ?>
        <div class="bt-alert bt-tone-<?php echo $this->problem === 'notgranted' ? 'amber' : 'red'; ?>" role="alert">
            <?php echo $e(Text::_($this->problem === 'notgranted' ? 'COM_BIOTIME_LEAVES_NOT_GRANTED' : 'COM_BIOTIME_ERROR_' . strtoupper($this->problem))); ?>
        </div>
    <?php else : ?>
        <div class="bt-stats bt-stats--5">
            <?php foreach ($cards as [$label, $value, $tone, $filter]) : ?>
                <?php $active = $filter === $this->status; ?>
                <a class="bt-stat bt-tone-<?php echo $tone; ?><?php echo $active ? ' is-active' : ''; ?>" href="<?php echo $this->filterUrl(['status' => $filter]); ?>#bt-board-title"<?php echo $active ? ' aria-current="true"' : ''; ?>>
                    <span class="bt-stat-label"><?php echo $e($label); ?></span><span class="bt-stat-value"><?php echo (int) $value; ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (count($this->all) >= LeaveReader::BOARD_MAX) : ?>
            <div class="bt-alert bt-tone-amber" role="status"><?php echo $e(Text::sprintf('COM_BIOTIME_LEAVESBOARD_CUT', LeaveReader::BOARD_MAX)); ?></div>
        <?php endif; ?>

        <section class="bt-panel" aria-labelledby="bt-board-title">
            <div class="bt-panel-head">
                <h2 class="bt-panel-title" id="bt-board-title"><?php echo $e(Text::sprintf('COM_BIOTIME_LEAVESBOARD_LIST', $f->date($this->from), $f->date($this->to))); ?></h2>
                <span class="bt-panel-count"><?php echo $e(Text::plural('COM_BIOTIME_LEAVES_N', count($this->requests))); ?></span>
            </div>
            <?php if ($this->requests === []) : ?>
                <p class="bt-panel-body bt-empty"><?php echo Text::_('COM_BIOTIME_LEAVESBOARD_NONE'); ?></p>
            <?php else : ?>
                <div class="bt-table-wrap">
                    <table class="bt-table bt-leaves-table">
                        <caption class="visually-hidden"><?php echo $e(Text::_('COM_BIOTIME_LEAVESBOARD_TITLE')); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_ID'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_MANAGER_EMPLOYEE'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_TYPE'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_DATE_FROM'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_DATE_TO'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_DURATION'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_STAGES'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_COL_STATUS'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($this->requests as $r) : ?>
                            <tr>
                                <th scope="row" class="bt-nowrap"><?php echo LayoutHelper::render('biotime.leaveid', ['request' => $r, 'target' => 'bt-leave-b' . (int) $r['id']]); ?></th>
                                <td class="bt-strong"><?php echo $who($r); ?></td>
                                <td><?php echo $e($r['leave'] !== '' ? $r['leave'] : '—'); ?></td>
                                <td class="bt-nowrap"><?php echo $e($at($r['from'])); ?></td>
                                <td class="bt-nowrap"><?php echo $e($at($r['to'])); ?></td>
                                <td class="bt-nowrap"><?php echo $e(Ui::leaveDuration($r)); ?></td>
                                <td><?php echo LayoutHelper::render('biotime.leavestages', ['stages' => $r['stages'], 'f' => $f]); ?></td>
                                <td><?php echo LayoutHelper::render('biotime.leavestatus', ['status' => $r['status']]); ?></td>
                            </tr>
                            <tr class="bt-leave-detail-row">
                                <td colspan="8"><?php echo LayoutHelper::render('biotime.leavedetails', ['request' => $r, 'f' => $f, 'id' => 'bt-leave-b' . (int) $r['id']]); ?></td>
                            </tr>
                            <?php if ($this->canDecide($r)) : ?>
                                <tr class="bt-leave-action-row">
                                    <td colspan="8"><?php echo $this->leaveActionForm('decide', (int) $r['id']); ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
