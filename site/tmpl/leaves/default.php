<?php

/**
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveRequest;
use BiotimePortal\Component\Biotime\Site\View\Ui;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;

/** @var \BiotimePortal\Component\Biotime\Site\View\Leaves\HtmlView $this */

/*
 * My Leaves (1.1.0): cards (requests, pending, approved, rejected, approved days), then one row
 * per leave request from ZKBioTime with its approval stages. 1.3.19: with leave actions on,
 * Cancel on a pending request no stage has decided yet. 1.3.20: with Request Leave on, the
 * Request Leave panel (closed until opened, or open again with what was typed when ZKBioTime
 * refused it): leave type, From and To date, From and To time (part of a day), reason.
 */

$f    = $this->f;
$e    = fn (?string $text): string => $this->escape((string) $text);
$at   = static fn (?string $t): string => $t === null ? '—' : $f->date(substr($t, 0, 10)) . ' ' . $f->time(substr($t, 11, 5) . ':00');
$days = static fn (?float $d): string => $d === null ? '—' : rtrim(rtrim(number_format($d, 2, '.', ''), '0'), '.');

$typed     = $this->requestForm;
$dateField = function (string $id, string $name) use ($e, $f, $typed): string {
    return '<input class="bt-input" type="text" id="' . $id . '" name="' . $name . '" autocomplete="off" maxlength="10" data-bt-datepicker'
        . ' pattern="\d{1,2}-\d{1,2}-\d{4}" placeholder="' . $e(Text::_('COM_BIOTIME_DATE_HINT')) . '"'
        . ' data-months="' . $e(implode(',', array_map([$f, 'monthName'], range(1, 12)))) . '"'
        . ' data-days="' . $e(implode(',', array_map(static fn (int $d): string => $f->weekday($d, true), range(1, 7)))) . '"'
        . ' data-month="' . $e($this->today !== '' ? substr($this->today, 5, 2) . '-' . substr($this->today, 0, 4) : '') . '"'
        . ' data-labels="' . $e((string) json_encode([
            'choose' => Text::_('COM_BIOTIME_DATE_CHOOSE'),
            'prev'   => Text::_('COM_BIOTIME_PREV_MONTH'),
            'next'   => Text::_('COM_BIOTIME_NEXT_MONTH'),
            'today'  => Text::_('COM_BIOTIME_DATE_TODAY'),
            'clear'  => Text::_('COM_BIOTIME_DATE_CLEAR'),
        ])) . '"'
        . ($name === 'from' ? ' required' : '')
        . ' value="' . $e($typed[$name] ?? '') . '">';
};

$cards = [
    [Text::_('COM_BIOTIME_LEAVES_CARD_REQUESTS'), (string) count($this->requests), 'ink'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_PENDING'), (string) $this->count(LeaveReader::PENDING), 'amber'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_APPROVED'), (string) $this->count(LeaveReader::APPROVED), 'green'],
    [Text::_('COM_BIOTIME_LEAVE_STATUS_REJECTED'), (string) $this->count(LeaveReader::REJECTED), 'red'],
    [Text::_('COM_BIOTIME_LEAVES_CARD_DAYS'), $days($this->approvedDays()), 'teal'],
];
?>
<div class="com-biotime biotime-leaves" data-bt-root="leaves">
    <div class="bt-head">
        <?php if ($this->showPageHeading) : ?>
            <h1 class="h2"><?php echo $e($this->pageHeading); ?></h1>
        <?php else : ?>
            <span></span>
        <?php endif; ?>
    </div>

    <?php if ($this->problem !== '') : ?>
        <div class="bt-alert bt-tone-<?php echo $this->problem === 'notgranted' ? 'amber' : 'red'; ?>" role="alert">
            <?php echo $e(Text::_($this->problem === 'notgranted' ? 'COM_BIOTIME_LEAVES_NOT_GRANTED' : 'COM_BIOTIME_ERROR_' . strtoupper($this->problem))); ?>
        </div>
    <?php else : ?>
        <div class="bt-stats bt-stats--5">
            <?php foreach ($cards as [$label, $value, $tone]) : ?>
                <div class="bt-stat bt-tone-<?php echo $tone; ?>"><span class="bt-stat-label"><?php echo $e($label); ?></span><span class="bt-stat-value"><?php echo $e($value); ?></span></div>
            <?php endforeach; ?>
        </div>

        <?php if ($this->leaveRequests) : ?>
            <details class="bt-panel bt-request" id="bt-request-leave"<?php echo $typed !== [] ? ' open' : ''; ?>>
                <summary class="bt-panel-head bt-request-head">
                    <span class="bt-panel-title"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST'); ?></span>
                    <span class="bt-btn bt-btn--sm bt-request-toggle" aria-hidden="true"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_NEW'); ?></span>
                </summary>
                <?php if ($this->leaveTypes === []) : ?>
                    <p class="bt-panel-body bt-empty"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_NO_TYPES'); ?></p>
                <?php else : ?>
                    <form class="bt-request-form" method="post" action="<?php echo $e($this->actionUrl); ?>">
                        <div class="bt-request-grid">
                            <div class="bt-request-field bt-request-field--wide">
                                <label class="bt-label" for="bt-request-type"><?php echo Text::_('COM_BIOTIME_LEAVE_TYPE'); ?></label>
                                <select class="bt-input" id="bt-request-type" name="pay_code" required>
                                    <option value=""><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_CHOOSE'); ?></option>
                                    <?php foreach ($this->leaveTypes as $type) : ?>
                                        <option value="<?php echo (int) $type['id']; ?>"<?php echo ($typed['pay_code'] ?? '') === (string) $type['id'] ? ' selected' : ''; ?>><?php echo $e($type['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="bt-request-field">
                                <label class="bt-label" for="bt-request-from"><?php echo Text::_('COM_BIOTIME_DATE_FROM'); ?></label>
                                <?php echo $dateField('bt-request-from', 'from'); ?>
                            </div>
                            <div class="bt-request-field">
                                <label class="bt-label" for="bt-request-to"><?php echo Text::_('COM_BIOTIME_DATE_TO'); ?></label>
                                <?php echo $dateField('bt-request-to', 'to'); ?>
                            </div>
                            <div class="bt-request-field">
                                <label class="bt-label" for="bt-request-from-time"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_FROM_TIME'); ?></label>
                                <input class="bt-input" type="time" id="bt-request-from-time" name="from_time" value="<?php echo $e($typed['from_time'] ?? ''); ?>">
                            </div>
                            <div class="bt-request-field">
                                <label class="bt-label" for="bt-request-to-time"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_TO_TIME'); ?></label>
                                <input class="bt-input" type="time" id="bt-request-to-time" name="to_time" value="<?php echo $e($typed['to_time'] ?? ''); ?>">
                            </div>
                            <div class="bt-request-field bt-request-field--full">
                                <label class="bt-label" for="bt-request-reason"><?php echo Text::_('COM_BIOTIME_LEAVE_REASON'); ?></label>
                                <textarea class="bt-input" id="bt-request-reason" name="reason" rows="2" maxlength="<?php echo LeaveRequest::REASON_MAX; ?>"><?php echo $e($typed['reason'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        <p class="bt-request-hint"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_HINT'); ?></p>
                        <div class="bt-request-actions">
                            <button type="submit" class="bt-btn" name="task" value="leave.request"><?php echo Text::_('COM_BIOTIME_LEAVE_REQUEST_SEND'); ?></button>
                        </div>
                        <input type="hidden" name="return" value="<?php echo $e($this->actionReturn); ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>

        <section class="bt-panel" aria-labelledby="bt-leaves-title">
            <div class="bt-panel-head">
                <h2 class="bt-panel-title" id="bt-leaves-title"><?php echo Text::_('COM_BIOTIME_LEAVES_LIST'); ?></h2>
                <span class="bt-panel-count"><?php echo $e(Text::plural('COM_BIOTIME_LEAVES_N', count($this->requests))); ?></span>
            </div>
            <?php if ($this->requests === []) : ?>
                <p class="bt-panel-body bt-empty"><?php echo Text::_('COM_BIOTIME_LEAVES_NONE'); ?></p>
            <?php else : ?>
                <div class="bt-table-wrap">
                    <table class="bt-table bt-leaves-table">
                        <caption class="visually-hidden"><?php echo Text::_('COM_BIOTIME_LEAVES_LIST'); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_TYPE'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_DATE_FROM'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_DATE_TO'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_DURATION'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_PUNCHES'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_COL_STATUS'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_STAGES'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_APPLIED'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_REASON'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_BIOTIME_LEAVE_ATTACHMENT'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($this->requests as $r) : ?>
                            <tr>
                                <th scope="row"><?php echo $e($r['leave'] !== '' ? $r['leave'] : '—'); ?></th>
                                <td class="bt-nowrap"><?php echo $e($at($r['from'])); ?></td>
                                <td class="bt-nowrap"><?php echo $e($at($r['to'])); ?></td>
                                <td class="bt-nowrap"><?php echo $e(Ui::leaveDuration($r)); ?></td>
                                <td><?php echo LayoutHelper::render('biotime.leavepunches', ['request' => $r, 'f' => $f]); ?></td>
                                <td><?php echo LayoutHelper::render('biotime.leavestatus', ['status' => $r['status']]); ?></td>
                                <td><?php echo LayoutHelper::render('biotime.leavestages', ['stages' => $r['stages'], 'f' => $f]); ?></td>
                                <td class="bt-nowrap"><?php echo $e($at($r['applied'])); ?></td>
                                <td><?php echo $e($r['reason'] ?? '—'); ?></td>
                                <td><?php echo $r['attachment'] !== null ? '<span class="bt-attachment">' . $e($r['attachment']) . '</span>' : '<span class="bt-check-none">—</span>'; ?></td>
                            </tr>
                            <?php if ($this->cancellable($r)) : ?>
                                <tr class="bt-leave-action-row">
                                    <td colspan="10"><?php echo $this->leaveActionForm('cancel', $r['id']); ?></td>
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
