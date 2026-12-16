<?php

/**
 * A leave request's details on My Leaves, My Approvals and the Leaves Dashboard (1.3.21), on a
 * grey band under the request, opened from its Leave ID (1.3.37; always shown in 1.3.34–1.3.36):
 * its punches (date, time, device), when it was applied for, the reason, the attachment (a PDF
 * sent with Request Leave is a download) and the decision remark.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;

/** @var array{request: array<string, mixed>, f: \BiotimePortal\Component\Biotime\Administrator\Support\Formatter, id: string} $displayData */
$r  = $displayData['request'];
$f  = $displayData['f'];
$e  = static fn (?string $t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
$at = static fn (?string $t): string => $t === null ? '—' : $f->date(substr($t, 0, 10)) . ' ' . $f->time(substr($t, 11, 5) . ':00');
?>
<dl class="bt-leave-details" id="<?php echo $e($displayData['id']); ?>">
    <div class="bt-leave-detail bt-leave-detail--wide">
        <dt><?php echo Text::_('COM_BIOTIME_LEAVE_PUNCHES'); ?></dt>
        <dd><?php echo LayoutHelper::render('biotime.leavepunches', ['request' => $r, 'f' => $f]); ?></dd>
    </div>
    <div class="bt-leave-detail">
        <dt><?php echo Text::_('COM_BIOTIME_LEAVE_APPLIED'); ?></dt>
        <dd><?php echo $e($at($r['applied'] ?? null)); ?></dd>
    </div>
    <div class="bt-leave-detail bt-leave-detail--wide">
        <dt><?php echo Text::_('COM_BIOTIME_LEAVE_REASON'); ?></dt>
        <dd><?php echo $e($r['reason'] ?? '—'); ?></dd>
    </div>
    <div class="bt-leave-detail">
        <dt><?php echo Text::_('COM_BIOTIME_LEAVE_ATTACHMENT'); ?></dt>
        <dd>
            <?php echo LayoutHelper::render('biotime.leaveattachment', ['request' => $r]); ?>
        </dd>
    </div>
    <?php if (($r['remark'] ?? null) !== null) : ?>
        <div class="bt-leave-detail bt-leave-detail--wide bt-leave-detail--row">
            <dt><?php echo Text::_('COM_BIOTIME_LEAVE_DECISION_REMARK'); ?></dt>
            <dd><?php echo $e($r['remark']); ?></dd>
        </div>
    <?php endif; ?>
</dl>
