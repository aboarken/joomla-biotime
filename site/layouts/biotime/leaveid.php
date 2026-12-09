<?php

/**
 * A leave request's ID (1.3.21), first in its row on My Leaves and My Approvals: a button that opens
 * the request's details in the row under it (leaves.js).
 * Without JavaScript the details are always shown and the ID is plain text.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/** @var array{request: array<string, mixed>, target: string} $displayData */
$r    = $displayData['request'];
$id   = (int) $r['id'];
?>
<button type="button" class="bt-leave-id" aria-expanded="true" aria-controls="<?php echo htmlspecialchars($displayData['target'], ENT_QUOTES, 'UTF-8'); ?>"
        title="<?php echo htmlspecialchars(Text::_('COM_BIOTIME_LEAVE_DETAILS'), ENT_QUOTES, 'UTF-8'); ?>">
    <span class="visually-hidden"><?php echo Text::_('COM_BIOTIME_LEAVE_DETAILS'); ?>, </span>#<?php echo $id; ?>
</button>
