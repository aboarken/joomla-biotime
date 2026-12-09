<?php

/**
 * A leave request's details (1.3.21), opened from its ID on My Leaves and My Approvals: when the
 * employee left and came back (with that day's punches), when it was applied for, the reason, the
 * attachment's name (a PDF sent with Request Leave is a download, 1.3.21) and the remark the
 * request was decided with.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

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
            <?php if (($r['attachment'] ?? null) === null) : ?>
                —
            <?php elseif (!empty($r['portal_file'])) : ?>
                <a class="bt-attachment-link" href="<?php echo $e(Route::_('index.php?option=com_biotime&task=leave.attachment&id=' . (int) $r['id'])); ?>"
                   download aria-label="<?php echo $e(Text::sprintf('COM_BIOTIME_LEAVE_ATTACHMENT_DOWNLOAD', $r['attachment'])); ?>"><?php echo $e($r['attachment']); ?></a>
            <?php else : ?>
                <span class="bt-attachment"><?php echo $e($r['attachment']); ?></span>
            <?php endif; ?>
        </dd>
    </div>
    <?php if (($r['remark'] ?? null) !== null) : ?>
        <div class="bt-leave-detail bt-leave-detail--wide bt-leave-detail--row">
            <dt><?php echo Text::_('COM_BIOTIME_LEAVE_DECISION_REMARK'); ?></dt>
            <dd><?php echo $e($r['remark']); ?></dd>
        </div>
    <?php endif; ?>
</dl>
