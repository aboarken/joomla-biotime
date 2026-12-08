<?php

/**
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveWriter;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

/**
 * A leave action form (1.3.19), sent with the form token to the page itself (LeaveController):
 *  - decide (My Approvals): a remark (needed to reject), Approve and Reject;
 *  - cancel (My Leaves): behind a small "Cancel request", a box asking to confirm, with a remark,
 *    "Yes, cancel request" and "Keep request" (closes it), so one click alone never cancels a request.
 * No script: it works the same without JavaScript and under a strict Content Security Policy.
 *
 * @var array{mode: string, id: int, action: string, return: string} $displayData
 */

$mode   = $displayData['mode'];
$id     = (int) $displayData['id'];
$e      = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$hidden = '<input type="hidden" name="id" value="' . $id . '">'
    . '<input type="hidden" name="return" value="' . $e($displayData['return']) . '">'
    . HTMLHelper::_('form.token');
$field  = 'bt-remark-' . $mode . '-' . $id;
?>
<?php if ($mode === 'decide') : ?>
    <form class="bt-leave-action" method="post" action="<?php echo $e($displayData['action']); ?>">
        <label class="visually-hidden" for="<?php echo $field; ?>"><?php echo Text::_('COM_BIOTIME_LEAVE_REMARK'); ?></label>
        <input class="bt-input bt-leave-remark" type="text" id="<?php echo $field; ?>" name="remark" maxlength="<?php echo LeaveWriter::REMARK_MAX; ?>"
               placeholder="<?php echo $e(Text::_('COM_BIOTIME_LEAVE_REMARK_HINT')); ?>" autocomplete="off">
        <span class="bt-leave-buttons">
            <button type="submit" class="bt-btn bt-btn--sm bt-btn--approve" name="task" value="leave.approve"><?php echo Text::_('COM_BIOTIME_LEAVE_APPROVE'); ?></button>
            <button type="submit" class="bt-btn bt-btn--sm bt-btn--reject" name="task" value="leave.reject"><?php echo Text::_('COM_BIOTIME_LEAVE_REJECT'); ?></button>
        </span>
        <?php echo $hidden; ?>
    </form>
<?php else : ?>
    <details class="bt-leave-cancel bt-tone-red">
        <summary class="bt-leave-cancel-toggle">
            <span class="bt-when-closed"><?php echo Text::_('COM_BIOTIME_LEAVE_CANCEL'); ?></span>
            <span class="bt-when-open"><?php echo Text::_('COM_BIOTIME_LEAVE_CANCEL_KEEP'); ?></span>
        </summary>
        <form class="bt-leave-action bt-leave-cancel-form" method="post" action="<?php echo $e($displayData['action']); ?>">
            <p class="bt-leave-cancel-question"><?php echo Text::_('COM_BIOTIME_LEAVE_CANCEL_QUESTION'); ?></p>
            <label class="visually-hidden" for="<?php echo $field; ?>"><?php echo Text::_('COM_BIOTIME_LEAVE_REMARK'); ?></label>
            <input class="bt-input bt-leave-remark" type="text" id="<?php echo $field; ?>" name="remark" maxlength="<?php echo LeaveWriter::REMARK_MAX; ?>"
                   placeholder="<?php echo $e(Text::_('COM_BIOTIME_LEAVE_CANCEL_HINT')); ?>" autocomplete="off">
            <button type="submit" class="bt-btn bt-btn--sm bt-btn--reject" name="task" value="leave.cancel"><?php echo Text::_('COM_BIOTIME_LEAVE_CANCEL_CONFIRM'); ?></button>
            <?php echo $hidden; ?>
        </form>
    </details>
<?php endif; ?>
