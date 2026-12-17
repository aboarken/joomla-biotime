<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\WeekdaySelection;
use PHPUnit\Framework\TestCase;

/** Manager Dashboard, "Days shown" (1.3.39): the days of the week the table and the report show. */
final class WeekdaySelectionTest extends TestCase
{
    public function testTheDaysChosenInAFormOrALink(): void
    {
        self::assertSame([1, 2, 3, 4, 7], WeekdaySelection::parse(['7', '1', '2', '3', '4']), 'a form, in order');
        self::assertSame([1, 2, 3, 4, 7], WeekdaySelection::parse('1,2,3,4,7'), 'a link');
        self::assertSame([5], WeekdaySelection::parse(['5', '5', '0', '8', 'x', ['6']]), 'valid days only, once');
        self::assertSame(WeekdaySelection::ALL, WeekdaySelection::parse(null), 'nothing chosen: every day');
        self::assertSame(WeekdaySelection::ALL, WeekdaySelection::parse(''));
        self::assertSame(WeekdaySelection::ALL, WeekdaySelection::parse(['0', '9']));
    }

    public function testTheLinkAndTheDatesShown(): void
    {
        self::assertSame('', WeekdaySelection::query(WeekdaySelection::ALL), 'every day: nothing in the link');
        self::assertSame('1,2,3,4,7', WeekdaySelection::query([1, 2, 3, 4, 7]));
        // 2026-11-06 is a Friday (5), 2026-11-08 a Sunday (7).
        self::assertFalse(WeekdaySelection::includes([1, 2, 3, 4, 7], '2026-11-06'));
        self::assertTrue(WeekdaySelection::includes([1, 2, 3, 4, 7], '2026-11-08'));
    }
}
