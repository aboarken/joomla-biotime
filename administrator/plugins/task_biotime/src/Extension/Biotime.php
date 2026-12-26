<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Plugin\Task\Biotime\Extension;

use BiotimePortal\Component\Biotime\Administrator\Extension\BiotimeComponent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Scheduled Tasks, "ZKBioTime: revoke unanswered leave requests" (1.3.52): what a portal page
 * load did until now (Integration Settings, "Revoke unanswered leave requests"), on Joomla's
 * schedule and with its result in the task's log.
 */
final class Biotime extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    /** The routine's name in Scheduled Tasks (#__scheduler_tasks.type); also in script.php. */
    public const ROUTINE = 'biotime.revoke.unanswered';

    protected const TASKS_MAP = [
        self::ROUTINE => [
            'langConstPrefix' => 'PLG_TASK_BIOTIME_REVOKE',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList' => 'advertiseRoutines',
            'onExecuteTask'     => 'revokeUnanswered',
        ];
    }

    public function revokeUnanswered(ExecuteTaskEvent $event): void
    {
        if ($event->getRoutineId() !== self::ROUTINE) {
            return;
        }

        $this->startRoutine($event);

        try {
            $app       = $this->getApplication();
            $component = $app->bootComponent('com_biotime');

            if (!$component instanceof BiotimeComponent) {
                throw new \RuntimeException('com_biotime is not installed or is disabled');
            }

            $days = $component->getSettingsRepository()->load()->autoRevokeDays();

            if ($days < 1) {
                // Not a failure: the task waits for the setting.
                $this->logTask(Text::_('PLG_TASK_BIOTIME_REVOKE_LOG_OFF'));
                $this->endRoutine($event, Status::OK);

                return;
            }

            // The remark written on the request: the same words as the portal's own, in this
            // plugin's language file (the site's language file is not loaded here).
            $this->loadLanguage();

            $revoked = $component->getUnansweredLeaves()->revoke($days, Text::plural('PLG_TASK_BIOTIME_REVOKE_REMARK', $days));
        } catch (\Throwable $e) {
            // E.g. no UPDATE grant, or ZKBioTime's database cannot be reached: the task fails, and
            // Scheduled Tasks shows it. No personal data: the class and the error's own text.
            $this->logTask(Text::sprintf('PLG_TASK_BIOTIME_REVOKE_LOG_FAILED', $e::class, $e->getMessage()), 'error');
            $this->endRoutine($event, Status::KNOCKOUT);

            return;
        }

        $this->logTask(
            $revoked === []
                ? Text::sprintf('PLG_TASK_BIOTIME_REVOKE_LOG_NONE', $days)
                : Text::sprintf('PLG_TASK_BIOTIME_REVOKE_LOG_DONE', \count($revoked), $days, implode(', ', $revoked))
        );
        $this->endRoutine($event, Status::OK);
    }
}
