<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Site\View\Manager\ExportColumns;
use PHPUnit\Framework\TestCase;

/** Manager Dashboard (1.3.39): the columns ticked above the table are the ones exported. */
final class ExportColumnsTest extends TestCase
{
    private const DATES = ['2026-11-01', '2026-11-02', '2026-11-03'];

    public function testOnlyTheTickedColumnsInTheTablesOrder(): void
    {
        self::assertSame(
            ['dates' => ['2026-11-01', '2026-11-03'], 'totals' => ['absence', 'total']],
            ExportColumns::parse(['total', '2026-11-03', 'absence', '2026-11-01'], self::DATES)
        );
        self::assertSame(['dates' => [], 'totals' => ['late']], ExportColumns::parse(['late'], self::DATES), 'totals only');
        self::assertSame(['dates' => ['2026-11-02'], 'totals' => []], ExportColumns::parse(['2026-11-02'], self::DATES), 'one date, no totals');
    }

    public function testNothingOrNothingValidExportsEveryColumn(): void
    {
        $all = ['dates' => self::DATES, 'totals' => ExportColumns::TOTALS];

        self::assertSame($all, ExportColumns::parse(null, self::DATES));
        self::assertSame($all, ExportColumns::parse([], self::DATES));
        self::assertSame($all, ExportColumns::parse(['2025-01-01', 'other', ['x']], self::DATES), 'not a date shown nor a total');
    }
}
