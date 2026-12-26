<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 1.3.50 (audit). Joomla gives every controller a "display" task, also as the task for a name it
 * does not know. The portal's checks (login, page permission, report token) are in
 * DisplayController::display(): any other site controller must refuse display itself, or
 * task=<controller>.display&view=... shows a page without them (until 1.3.49 the Leaves Dashboard,
 * with every employee's requests, to a visitor who was not logged in).
 */
final class SiteControllerTest extends TestCase
{
    public function testOnlyDisplayControllerShowsPages(): void
    {
        $files = glob(\dirname(__DIR__, 2) . '/site/src/Controller/*Controller.php') ?: [];
        self::assertGreaterThanOrEqual(2, \count($files));

        foreach ($files as $file) {
            if (basename($file) === 'DisplayController.php') {
                continue;
            }

            $source = (string) file_get_contents($file);
            self::assertSame(
                1,
                preg_match('/public function display\(\$cachable = false, \$urlparams = \[\]\)\s*\{\s*throw new RouteNotFoundException\(/', $source),
                basename($file) . ' must refuse the display task'
            );
        }
    }

    public function testTheLeavesDashboardModelChecksTheUserItself(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/site/src/Model/LeavesboardModel.php');
        self::assertSame(1, preg_match('/public function requests\(string \$from, string \$to\): array\s*\{[^}]*\$this->identity\(\);[^}]*zkb\.leavesboard\.view/s', $source));
    }
}
