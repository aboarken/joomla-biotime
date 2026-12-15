<?php

/**
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;

/** @var \BiotimePortal\Component\Biotime\Site\View\Approvals\HtmlView $this */

/*
 * My Approvals (1.1.0): cards, the leave requests waiting at the employee's stage in ZKBioTime
 * (the longest waiting first), then the stages they approved or rejected. 1.3.19: with leave
 * actions on, Approve and Reject (with a remark) on each waiting request. 1.3.30: each request is
 * a card with every detail shown, as on My Leaves (layout biotime.leavecard).
 */

$f    = $this->f;
$e    = fn (?string $text): string => $this->escape((string) $text);

$cards = [
    [Text::_('COM_BIOTIME_APPROVALS_CARD_WAITING'), (string) count($this->waiting), 'amber'],
    [Text::_('COM_BIOTIME_APPROVALS_CARD_DECIDED'), (string) count($this->decided), 'ink'],
    [Text::_('COM_BIOTIME_APPROVALS_CARD_APPROVED'), (string) $this->decidedCount(LeaveReader::APPROVED), 'green'],
    [Text::_('COM_BIOTIME_APPROVALS_CARD_REJECTED'), (string) $this->decidedCount(LeaveReader::REJECTED), 'red'],
];
?>
<div class="com-biotime biotime-approvals" data-bt-root="approvals">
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
        <div class="bt-stats">
            <?php foreach ($cards as [$label, $value, $tone]) : ?>
                <div class="bt-stat bt-tone-<?php echo $tone; ?>"><span class="bt-stat-label"><?php echo $e($label); ?></span><span class="bt-stat-value"><?php echo $e($value); ?></span></div>
            <?php endforeach; ?>
        </div>

        <section class="bt-panel" aria-labelledby="bt-waiting-title">
            <div class="bt-panel-head">
                <h2 class="bt-panel-title" id="bt-waiting-title"><?php echo Text::_('COM_BIOTIME_APPROVALS_WAITING'); ?></h2>
                <span class="bt-panel-count"><?php echo $e(Text::plural('COM_BIOTIME_LEAVES_N', count($this->waiting))); ?></span>
            </div>
            <?php if ($this->waiting === []) : ?>
                <p class="bt-panel-body bt-empty"><?php echo Text::_('COM_BIOTIME_APPROVALS_NONE_WAITING'); ?></p>
            <?php else : ?>
                <ol class="bt-leave-cards">
                    <?php foreach ($this->waiting as $r) : ?>
                        <?php echo LayoutHelper::render('biotime.leavecard', [
                            'request' => $r, 'f' => $f, 'id' => 'bt-leave-w' . (int) $r['approval_id'], 'employee' => true,
                            'approvalId' => (int) $r['approval_id'],
                            'footer'     => $this->leaveActions ? $this->leaveActionForm('decide', $r['id']) : '',
                        ]); ?>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>

        <section class="bt-panel" aria-labelledby="bt-decided-title">
            <div class="bt-panel-head">
                <h2 class="bt-panel-title" id="bt-decided-title"><?php echo Text::_('COM_BIOTIME_APPROVALS_DECIDED'); ?></h2>
                <span class="bt-panel-count"><?php echo $e(Text::plural('COM_BIOTIME_LEAVES_N', count($this->decided))); ?></span>
            </div>
            <?php if ($this->decided === []) : ?>
                <p class="bt-panel-body bt-empty"><?php echo Text::_('COM_BIOTIME_APPROVALS_NONE_DECIDED'); ?></p>
            <?php else : ?>
                <ol class="bt-leave-cards">
                    <?php foreach ($this->decided as $r) : ?>
                        <?php echo LayoutHelper::render('biotime.leavecard', [
                            'request' => $r, 'f' => $f, 'id' => 'bt-leave-d' . (int) $r['approval_id'], 'employee' => true,
                            'approvalId' => (int) $r['approval_id'], 'decision' => $r['decision'],
                        ]); ?>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
