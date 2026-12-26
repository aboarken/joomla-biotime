<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Audit\DbAuditLog;
use BiotimePortal\Component\Biotime\Administrator\Cache\DbUserCache;
use BiotimePortal\Component\Biotime\Administrator\Database\DbException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Support\RegexLimit;
use BiotimePortal\Component\Biotime\Administrator\Support\SourceException;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Exception\RouteNotFoundException;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * Every portal page passes through here:
 *  1. login required;
 *  2. a known view and its Joomla permission (403 otherwise);
 *  3. a matched ZKBioTime employee (otherwise only the "could not be matched" page).
 *
 * 1.2.6: the employee's own pages open at once. When the data they were last shown with is older
 * than the cache time (but at most a few days), the page is shown with it and the note "Showing
 * your data from … Updating…" above the title; the page then asks for itself again in the
 * background (bt_fresh=1, never from older data) and replaces its content (media/js/refresh.js).
 */
final class DisplayController extends BaseController
{
    use IdentityGuardTrait;

    /** view => required permission; a list means any one of them. */
    public const VIEWS = [
        'dashboard'  => 'zkb.dashboard.view',
        'attendance' => 'zkb.attendance.view',
        'calendar'   => 'zkb.calendar.view',
        'punches'    => 'zkb.punches.view',
        'day'        => ['zkb.attendance.view', 'zkb.calendar.view', 'zkb.dashboard.view'],
        'manager'    => 'zkb.manager.view',
        'leaves'     => 'zkb.leaves.view',
        'approvals'  => 'zkb.approvals.view',
        // 1.3.36: every employee's leave requests (the menu item chooses the leave types).
        'leavesboard' => 'zkb.leavesboard.view',
    ];

    /**
     * Pages that may open with older data while they update (1.2.6; every portal page since
     * 1.2.8). 1.3.28: also My Approvals' waiting list and the Manager Dashboard's departments and
     * team; the update that follows reads them as they are now. Never the printed report nor the PDF.
     */
    private const STALE_VIEWS = ['dashboard', 'attendance', 'calendar', 'punches', 'day', 'manager', 'leaves', 'approvals'];

    protected $default_view = 'dashboard';

    /**
     * How often (seconds) page loads look for unanswered leave requests (1.3.26); since 1.3.51 for
     * the whole site, not once per user.
     */
    public const REVOKE_EVERY = 900;

    /** The scheduled task's routine (plg_task_biotime, Biotime::ROUTINE). */
    private const REVOKE_ROUTINE = 'biotime.revoke.unanswered';

    /** Audit entries are kept this many days (1.3.51). */
    public const AUDIT_DAYS = 365;

    /**
     * The pages that read many employees, and how often one user may open them in an hour
     * (1.3.51; a visit can be two requests: the page, then its update).
     */
    public const HEAVY_VIEWS    = ['manager', 'leavesboard'];
    public const HEAVY_PER_HOUR = 300;

    public function display($cachable = false, $urlparams = [])
    {
        $this->noCache();

        if (!$this->requireLogin()) {
            return $this;
        }

        $view = $this->input->getCmd('view', $this->default_view);

        if (!isset(self::VIEWS[$view])) {
            throw new RouteNotFoundException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        // Only the Manager Dashboard's report has a page of its own (format=raw, 1.1.2): it is
        // the report without the site template, its cookie notices and pop-ups.
        $format = $this->input->getCmd('format', 'html');

        if (
            $format !== 'html'
            && ($format !== 'raw' || $view !== 'manager' || !\in_array($this->input->getCmd('layout', ''), ['print', 'pdf'], true))
        ) {
            throw new RouteNotFoundException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        $user    = $this->app->getIdentity();
        $allowed = array_filter((array) self::VIEWS[$view], static fn (string $a): bool => $user->authorise($a, 'com_biotime'));

        if ($allowed === []) {
            throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
        }

        $raw = $this->input->getCmd('format', 'html') !== 'html';

        // The report (PDF or print page, 1.3.7 audit) reads the whole team without the cache and
        // counts against the manager's hourly limit: only from the dashboard's own buttons, which
        // carry the form token, never from a link or image on another page.
        if ($view === 'manager' && \in_array($this->input->getCmd('layout', ''), ['print', 'pdf'], true) && !$this->checkToken('get', false)) {
            throw new NotAllowed(Text::_('COM_BIOTIME_REPORT_EXPIRED'), 403);
        }

        // A normal page load may open with older data; the update itself (bt_fresh) never does.
        $fresh = $this->input->getBool('bt_fresh', false);
        $cache = $this->biotime()->getUserCache();
        $report = $view === 'manager' && \in_array($this->input->getCmd('layout', ''), ['print', 'pdf'], true);
        $cache->allowStale(!$fresh && !$report && \in_array($view, self::STALE_VIEWS, true) && $this->input->getCmd('format', 'html') === 'html');

        try {
            $identity = $this->currentIdentity();
        } catch (SourceException $e) {
            // The report file or page has no "could not be matched" page of its own (1.3.7).
            if ($raw) {
                throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
            }

            $this->input->set('view', 'unmatched');
            $this->input->set('layout', 'unavailable');
            $this->input->set('kind', $e->getKind());

            return parent::display(false, $urlparams);
        }

        if (!$identity->isMatched()) {
            if ($raw) {
                throw new NotAllowed(Text::_('COM_BIOTIME_NOT_AUTHORISED'), 403);
            }

            $this->input->set('view', 'unmatched');
            $this->input->set('layout', 'default');
        } elseif ($view !== 'manager' || !\in_array($this->input->getCmd('layout', 'default'), $this->input->getCmd('format', 'html') === 'html' ? ['print'] : ['print', 'pdf'], true)) {
            // Only the layouts the component has (1.0.18): the Manager Dashboard's report is the
            // one layout a request may choose (print; pdf only as the file, format=raw, 1.2.0);
            // anything else is the page itself.
            $this->input->set('layout', 'default');
        }

        if ($identity->isMatched() && !$raw) {
            $this->limitHeavyPage($view);
            $this->revokeUnanswered();
            $this->housekeeping();
        }

        // 1.3.35: a long page (the Manager Dashboard for months of a team) is still passed through
        // Joomla's own regular expressions after it is made (SEF links); see RegexLimit.
        RegexLimit::atLeast();

        $result = parent::display(false, $urlparams);
        $since  = $cache->staleSince();

        if ($since !== null && !$fresh) {
            $this->updateInBackground($since);
        }

        return $result;
    }

    /**
     * Integration Settings, "Revoke unanswered leave requests" (1.3.26): pending requests with no
     * approval action for the days chosen are revoked in ZKBioTime. Since 1.3.52 that is the work
     * of the scheduled task (System → Scheduled Tasks, plg_task_biotime); while no such task is
     * enabled a portal page load does it, at most every REVOKE_EVERY seconds for the whole site.
     * A refusal (no UPDATE grant) or an error never stops the page.
     */
    private function revokeUnanswered(): void
    {
        $component = $this->biotime();
        $days      = $component->getSettingsRepository()->load()->autoRevokeDays();
        $session   = $this->app->getSession();
        $now       = time();

        if ($days < 1 || $now - (int) $session->get('com_biotime.revoke_checked', 0) < self::REVOKE_EVERY) {
            return;
        }

        $session->set('com_biotime.revoke_checked', $now);

        // Once for the whole site (1.3.51): until then every user's session looked on its own.
        if (!$this->due('revoke', self::REVOKE_EVERY) || $this->revokeIsScheduled()) {
            return;
        }

        try {
            $component->getUnansweredLeaves()->revoke($days, Text::plural('COM_BIOTIME_LEAVE_AUTO_REVOKED_REMARK', $days), (int) $this->app->getIdentity()->id);
        } catch (LeaveActionException | DbException $e) {
            $component->getLogger()->warning('Unanswered leave requests could not be revoked (' . $e::class . ': ' . $e->getMessage() . ')');
        }
    }

    /**
     * Whether an enabled scheduled task revokes unanswered requests (1.3.52): then page loads
     * leave it to the task. Unknown (no Scheduled Tasks table): no.
     */
    private function revokeIsScheduled(): bool
    {
        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' = ' . $db->quote(self::REVOKE_ROUTINE))
                ->where($db->quoteName('state') . ' = 1');

            return (int) $db->setQuery($query)->loadResult() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the site-wide job $name is due: at most once every $seconds, for all users together
     * (a small file in Joomla's temporary folder holds when it last ran). When the folder cannot be
     * written, the job runs (as before 1.3.51, limited per session by the caller).
     */
    private function due(string $name, int $seconds): bool
    {
        $file = rtrim((string) $this->app->get('tmp_path', JPATH_ROOT . '/tmp'), '/\\') . '/com_biotime_' . $name . '.stamp';
        $last = @filemtime($file);

        if ($last !== false && time() - $last < $seconds) {
            return false;
        }

        @touch($file);

        return true;
    }

    /** Once a day for the whole site (1.3.51): old audit entries and cache rows are deleted. */
    private function housekeeping(): void
    {
        $session = $this->app->getSession();

        if (time() - (int) $session->get('com_biotime.housekeeping', 0) < 3600) {
            return;
        }

        $session->set('com_biotime.housekeeping', time());

        if (!$this->due('daily', 86400)) {
            return;
        }

        try {
            $component = $this->biotime();
            $audit     = $component->getAuditLog();

            if ($audit instanceof DbAuditLog) {
                $audit->prune(new \DateTimeImmutable('-' . self::AUDIT_DAYS . ' days', new \DateTimeZone('UTC')));
            }

            $cache = $component->getUserCache();

            if ($cache instanceof DbUserCache) {
                $cache->purge();
            }
        } catch (\Throwable $e) {
            // Never stops a page.
            $this->biotime()->getLogger()->warning('Daily clean-up failed (' . $e::class . ')');
        }
    }

    /**
     * The Manager Dashboard and the Leaves Dashboard read many employees from ZKBioTime: one user
     * opens them at most HEAVY_PER_HOUR times an hour (counted in the session, 1.3.51).
     */
    private function limitHeavyPage(string $view): void
    {
        if (!\in_array($view, self::HEAVY_VIEWS, true)) {
            return;
        }

        $session = $this->app->getSession();
        $since   = time() - 3600;
        $loads   = array_values(array_filter((array) $session->get('com_biotime.heavy', []), static fn ($t): bool => \is_int($t) && $t > $since));

        if (\count($loads) >= self::HEAVY_PER_HOUR) {
            throw new \RuntimeException(Text::_('COM_BIOTIME_TOO_MANY_REQUESTS'), 429);
        }

        $loads[] = time();
        $session->set('com_biotime.heavy', $loads);
    }

    /**
     * The page was shown with older data: it asks for itself again (the component's part only,
     * never from older data) and replaces its content, see media/js/refresh.js.
     */
    private function updateInBackground(int $since): void
    {
        // Path and query of this page on this site only: never a "//host" (protocol-relative) path.
        // Never "//host" or "/\host" (both read as another site by browsers, 1.3.7).
        $page = new Uri('/' . ltrim(Uri::getInstance()->toString(['path', 'query']), '/\\'));
        $page->setVar('bt_fresh', '1');
        $part = clone $page;
        $part->setVar('tmpl', 'component');

        $document = $this->app->getDocument();
        $document->addScriptOptions('com_biotime.refresh', [
            'url'   => $part->toString(['path', 'query']),
            'page'  => $page->toString(['path', 'query']),
            'since' => HTMLHelper::_('date', gmdate('Y-m-d H:i:s', $since), Text::_('DATE_FORMAT_LC2')),
        ]);

        // Without JavaScript nothing would replace the older data: the page reloads at once with
        // current data (that page never opens with older data, so this happens only once).
        $document->addCustomTag('<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($page->toString(['path', 'query']), ENT_QUOTES, 'UTF-8') . '"></noscript>');

        Text::script('COM_BIOTIME_REFRESH_UPDATING');
        Text::script('COM_BIOTIME_REFRESH_FAILED');
        Text::script('COM_BIOTIME_REFRESH_READY');
        Text::script('COM_BIOTIME_REFRESH_RELOAD');

        $assets = $document->getWebAssetManager();
        $assets->getRegistry()->addExtensionRegistryFile('com_biotime');
        $assets->useScript('com_biotime.refresh');
    }
}
