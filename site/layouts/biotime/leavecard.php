<?php

/**
 * One leave request as a card (1.3.29 My Leaves; 1.3.30 also My Approvals): every detail shown,
 * its own background and an edge in its status colour.
 *  - head: the Leave ID (and the Approval ID on My Approvals), the leave type, the employee (My
 *    Approvals) and the request's status;
 *  - From, To, Duration, Applied;
 *  - boxes: the approver's own decision (My Approvals, decided), the approval stages, the punches,
 *    and the reason, attachment and decision remark;
 *  - footer: Cancel request (My Leaves) or the remark with Approve and Reject (My Approvals).
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Site\View\Ui;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;

/**
 * @var array{request: array<string, mixed>, f: \BiotimePortal\Component\Biotime\Administrator\Support\Formatter,
 *            id: string, employee?: bool, approvalId?: ?int, decision?: ?array<string, mixed>, footer?: string} $displayData
 */
$r        = $displayData['request'];
$f        = $displayData['f'];
$id       = $displayData['id'];
$decision = $displayData['decision'] ?? null;
$footer   = $displayData['footer'] ?? '';
$e        = static fn (?string $t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
$at       = static fn (?string $t): string => $t === null ? '—' : $f->date(substr($t, 0, 10)) . ' ' . $f->time(substr($t, 11, 5) . ':00');
$tone     = Ui::leaveStatus((int) $r['status'])[1];
$approval = $displayData['approvalId'] ?? null;
?>
<li class="bt-leave-card bt-tone-<?php echo $e($tone); ?>">
    <article aria-labelledby="<?php echo $e($id); ?>">
        <header class="bt-leave-card-head">
            <div class="bt-leave-card-name">
                <span class="bt-leave-card-id">
                    <?php if ($approval !== null) : ?>
                        <span><?php echo Text::_('COM_BIOTIME_APPROVAL_ID'); ?> #<?php echo (int) $approval; ?></span>
                        <span aria-hidden="true">·</span>
                    <?php endif; ?>
                    <span><?php echo Text::_('COM_BIOTIME_LEAVE_ID'); ?> #<?php echo (int) $r['id']; ?></span>
                </span>
                <h3 class="bt-leave-card-title" id="<?php echo $e($id); ?>"><?php echo $e(($r['leave'] ?? '') !== '' ? $r['leave'] : '—'); ?></h3>
                <?php if (!empty($displayData['employee'])) : ?>
                    <p class="bt-leave-card-who">
                        <strong><?php echo $e($r['employee'] ?? ''); ?></strong>
                        <span class="bt-sub"><?php echo $e(implode(' · ', array_filter([$r['emp_code'] ?? '', $r['department'] ?? '']))); ?></span>
                    </p>
                <?php endif; ?>
            </div>
            <?php echo LayoutHelper::render('biotime.leavestatus', ['status' => $r['status']]); ?>
        </header>
        <dl class="bt-leave-facts">
            <div><dt><?php echo Text::_('COM_BIOTIME_DATE_FROM'); ?></dt><dd><?php echo $e($at($r['from'] ?? null)); ?></dd></div>
            <div><dt><?php echo Text::_('COM_BIOTIME_DATE_TO'); ?></dt><dd><?php echo $e($at($r['to'] ?? null)); ?></dd></div>
            <div><dt><?php echo Text::_('COM_BIOTIME_LEAVE_DURATION'); ?></dt><dd><?php echo $e(Ui::leaveDuration($r)); ?></dd></div>
            <div><dt><?php echo Text::_('COM_BIOTIME_LEAVE_APPLIED'); ?></dt><dd><?php echo $e($at($r['applied'] ?? null)); ?></dd></div>
        </dl>
        <div class="bt-leave-card-body">
            <?php if ($decision !== null) : ?>
                <section class="bt-leave-box bt-leave-box--mine">
                    <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_APPROVALS_YOUR_DECISION'); ?></h4>
                    <p class="bt-leave-reason">
                        <?php echo LayoutHelper::render('biotime.leavestatus', ['status' => $decision['status']]); ?>
                        <span class="bt-sub"><?php echo $e(implode(' · ', array_filter([($decision['stage'] ?? '') !== '' ? $decision['stage'] : null, $at($decision['time'] ?? null)]))); ?></span>
                    </p>
                    <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_REMARK'); ?></h4>
                    <p class="bt-leave-reason"><?php echo $e($decision['remark'] ?? '—'); ?></p>
                </section>
            <?php endif; ?>
            <section class="bt-leave-box">
                <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_STAGES'); ?></h4>
                <?php echo LayoutHelper::render('biotime.leavestages', ['stages' => $r['stages'] ?? [], 'f' => $f]); ?>
            </section>
            <section class="bt-leave-box">
                <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_PUNCHES'); ?></h4>
                <?php echo LayoutHelper::render('biotime.leavepunches', ['request' => $r, 'f' => $f]); ?>
            </section>
            <section class="bt-leave-box">
                <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_REASON'); ?></h4>
                <p class="bt-leave-reason"><?php echo $e($r['reason'] ?? '—'); ?></p>
                <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_ATTACHMENT'); ?></h4>
                <p class="bt-leave-reason"><?php echo LayoutHelper::render('biotime.leaveattachment', ['request' => $r]); ?></p>
                <?php if (($r['remark'] ?? null) !== null) : ?>
                    <h4 class="bt-leave-box-title"><?php echo Text::_('COM_BIOTIME_LEAVE_DECISION_REMARK'); ?></h4>
                    <p class="bt-leave-reason"><?php echo $e($r['remark']); ?></p>
                <?php endif; ?>
            </section>
        </div>
        <?php if ($footer !== '') : ?>
            <footer class="bt-leave-card-foot"><?php echo $footer; ?></footer>
        <?php endif; ?>
    </article>
</li>
