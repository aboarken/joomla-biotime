<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Extension\BiotimeComponent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\CheckboxesField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

/**
 * ZKBioTime's leave types as checkboxes (1.3.36: the Leaves Dashboard menu item's "Leave types"),
 * read from ZKBioTime when the form opens. Types saved before but no longer read stay listed, by id,
 * so saving never drops them silently.
 */
final class LeavetypesField extends CheckboxesField
{
    protected $type = 'Leavetypes';

    protected function getOptions()
    {
        $options = parent::getOptions();
        $types   = [];

        try {
            $component = Factory::getApplication()->bootComponent('com_biotime');

            if ($component instanceof BiotimeComponent && $component->getSettingsRepository()->load()->readsDatabase()) {
                $types = $component->getLeaveReader()->leaveTypes();
            }
        } catch (\Throwable) {
            // ZKBioTime cannot be read now: the saved choices are still listed below.
        }

        $listed = [];

        foreach ($types as $type) {
            $options[] = HTMLHelper::_('select.option', (string) $type['id'], $type['name']);
            $listed[]  = (string) $type['id'];
        }

        foreach ((array) $this->value as $saved) {
            $saved = (string) $saved;

            if ($saved !== '' && ctype_digit($saved) && !\in_array($saved, $listed, true)) {
                $options[] = HTMLHelper::_('select.option', $saved, Text::sprintf('COM_BIOTIME_SETTINGS_LEAVE_TYPE_ID', $saved));
            }
        }

        return $options;
    }
}
