<?php

/**
 * The month the page shows, for the page heading row. The previous / next month buttons were
 * removed in 1.3.13: the month and year are chosen in the filter bar.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/** @var array{view: string, year: int, month: int, today?: string, f: \BiotimePortal\Component\Biotime\Administrator\Support\Formatter, extra?: array<string, string>} $displayData */
$f     = $displayData['f'];
$e     = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
$month = $f->monthName((int) $displayData['month']) . ' ' . \sprintf('%04d', (int) $displayData['year']);
?>
<nav class="bt-monthnav" aria-label="<?php echo $e(Text::_('COM_BIOTIME_MONTH')); ?>">
    <p class="bt-monthnav-title" aria-current="date"><?php echo $e($month); ?></p>
</nav>
