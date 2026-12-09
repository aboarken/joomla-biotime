<?php

/**
 * A leave request's punches (1.3.27): every punch on the leave's days, each with its date, time
 * and device (LeaveAway::punches()). "—" without punches, for a rejected or revoked request, and
 * when they could not be read.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAway;
use Joomla\CMS\Language\Text;

/** @var array{request: array<string, mixed>, f: \BiotimePortal\Component\Biotime\Administrator\Support\Formatter} $displayData */
$f       = $displayData['f'];
$punches = LeaveAway::punches($displayData['request']);
$e       = static fn (?string $t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
?>
<?php if ($punches === []) : ?>
    <span class="bt-check-none">—</span>
<?php else : ?>
    <ul class="bt-leave-punches">
        <?php foreach ($punches as $p) : ?>
            <li>
                <span class="bt-nowrap"><?php echo $e($f->date($p['date'])); ?></span>
                <strong class="bt-nowrap"><?php echo $e($f->time($p['time'] . ':00')); ?></strong>
                <span class="bt-sub"><?php echo $p['device'] !== '' ? $e($p['device']) : $e(Text::_('COM_BIOTIME_LEAVE_DEVICE_UNKNOWN')); ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
