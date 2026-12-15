<?php

/**
 * A leave request's attachment (1.3.21; its own layout since 1.3.29): "—", a download for a PDF the
 * portal keeps (LeaveController::attachment()), or the name of a file ZKBioTime keeps itself.
 *
 * @license GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var array{request: array<string, mixed>} $displayData */
$r = $displayData['request'];
$e = static fn (?string $t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
?>
<?php if (($r['attachment'] ?? null) === null) : ?>
    —
<?php elseif (!empty($r['portal_file'])) : ?>
    <a class="bt-attachment-link" href="<?php echo $e(Route::_('index.php?option=com_biotime&task=leave.attachment&id=' . (int) $r['id'])); ?>"
       download aria-label="<?php echo $e(Text::sprintf('COM_BIOTIME_LEAVE_ATTACHMENT_DOWNLOAD', $r['attachment'])); ?>"><?php echo $e($r['attachment']); ?></a>
<?php else : ?>
    <span class="bt-attachment"><?php echo $e($r['attachment']); ?></span>
<?php endif; ?>
