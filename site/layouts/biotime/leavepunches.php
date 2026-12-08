<?php

/**
 * When the employee left and came back on a leave request (1.3.20, LeaveAway): for part of a day,
 * Left and Back with a warning when they left before or came back after the approved time, or did
 * not punch on leaving or on return; under it, all that day's punches. For whole days, the punches
 * of any leave day (they punched while on leave), or "Whole day, no punches". "—" when they could
 * not be read.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAway;
use Joomla\CMS\Language\Text;

/** @var array{request: array<string, mixed>, f: \BiotimePortal\Component\Biotime\Administrator\Support\Formatter} $displayData */
$f     = $displayData['f'];
$days  = LeaveAway::days($displayData['request']);
$e     = static fn (?string $t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
$time  = static fn (?string $t): string => $t === null ? '—' : $f->time($t . ':00');
$many  = count($days) > 1;
$read  = is_array($displayData['request']['punches'] ?? null);
$part  = LeaveAway::isPart($displayData['request']);
$badge = static fn (string $tone, string $text): string => '<span class="bt-badge bt-tone-' . $tone . '"><span class="bt-dot" aria-hidden="true"></span>' . $text . '</span>';
?>
<?php if (!$read) : ?>
    <span class="bt-check-none">—</span>
<?php elseif ($days === []) : ?>
    <span class="bt-leave-kind"><?php echo Text::_($part ? 'COM_BIOTIME_LEAVE_PART_DAY' : 'COM_BIOTIME_LEAVE_WHOLE_DAY'); ?></span>
    <span class="bt-sub"><?php echo Text::_($part ? 'COM_BIOTIME_LEAVE_NO_PUNCHES_DAY' : 'COM_BIOTIME_LEAVE_NO_PUNCHES'); ?></span>
<?php else : ?>
    <?php if (!$part) : ?><span class="bt-leave-kind"><?php echo Text::_('COM_BIOTIME_LEAVE_WHOLE_DAY'); ?></span><?php endif; ?>
    <ul class="bt-leave-punches">
        <?php foreach ($days as $d) : ?>
            <li>
                <?php if ($d['kind'] === LeaveAway::PART) : ?>
                    <span class="bt-away">
                        <span class="bt-nowrap"><?php echo Text::_('COM_BIOTIME_LEAVE_LEFT'); ?> <strong><?php echo $e($time($d['left'])); ?></strong></span>
                        <span class="bt-nowrap"><?php echo Text::_('COM_BIOTIME_LEAVE_BACK'); ?> <strong><?php echo $e($time($d['back'])); ?></strong></span>
                    </span>
                    <?php if ($d['early'] > 0) : ?><?php echo $badge('amber', $e(Text::plural('COM_BIOTIME_LEAVE_LEFT_EARLY_N', $d['early']))); ?><?php endif; ?>
                    <?php if ($d['late'] > 0) : ?><?php echo $badge('red', $e(Text::plural('COM_BIOTIME_LEAVE_BACK_LATE_N', $d['late']))); ?><?php endif; ?>
                    <?php if ($d['noLeft']) : ?><?php echo $badge('amber', $e(Text::_('COM_BIOTIME_LEAVE_NO_LEFT'))); ?><?php endif; ?>
                    <?php if ($d['noReturn']) : ?><?php echo $badge('red', $e(Text::_('COM_BIOTIME_LEAVE_NO_RETURN'))); ?><?php endif; ?>
                <?php else : ?>
                    <?php echo $badge('amber', $e(Text::_('COM_BIOTIME_LEAVE_PUNCHED_ON_LEAVE'))); ?>
                <?php endif; ?>
                <span class="bt-sub"><?php echo $many || $d['kind'] === LeaveAway::WHOLE ? $e($f->date($d['date'])) . ': ' : ''; ?><span class="visually-hidden"><?php echo Text::_('COM_BIOTIME_LEAVE_DAY_PUNCHES'); ?> </span><?php echo $e(implode(' · ', array_map($time, $d['times']))); ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
