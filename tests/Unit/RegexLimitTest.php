<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Support\RegexLimit;
use PHPUnit\Framework\TestCase;

/**
 * 1.3.35: a portal page raises PHP's regular expression limit, so Joomla's SEF plugin can still
 * process a long page (the Manager Dashboard for months of a team).
 */
final class RegexLimitTest extends TestCase
{
    private string $before;

    private string $jit;

    protected function setUp(): void
    {
        $this->before = (string) ini_get('pcre.backtrack_limit');
        $this->jit    = (string) ini_get('pcre.jit');
    }

    protected function tearDown(): void
    {
        ini_set('pcre.backtrack_limit', $this->before);
        ini_set('pcre.jit', $this->jit);
    }

    public function testTheLimitIsRaisedButNeverLowered(): void
    {
        ini_set('pcre.backtrack_limit', '1000000');
        self::assertSame(RegexLimit::PAGE, RegexLimit::atLeast());
        self::assertSame((string) RegexLimit::PAGE, ini_get('pcre.backtrack_limit'));

        ini_set('pcre.backtrack_limit', '90000000');
        self::assertSame(90_000_000, RegexLimit::atLeast());
        self::assertSame('90000000', ini_get('pcre.backtrack_limit'), 'a higher limit is kept');
    }

    public function testALongPageNoLongerStopsJoomlasLinkExpression(): void
    {
        // A whole page passed through one expression after it is made (as Joomla's system plugins
        // do), with 4 MB of table cells.
        $page = '<body>' . str_repeat('<td class="bt-inout"><a href="index.php?option=com_biotime&amp;view=day&amp;date=2026-11-02">07:42</a></td>', 40000) . '</body>';
        $sef  = '#<body>(.*?)</body>#s';

        // Without PCRE's JIT (as on many hosts) the backtracking limit applies.
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1000');
        self::assertTrue(preg_replace($sef, '<body>$1</body>', $page) === null && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR, 'a low limit stops it');

        RegexLimit::atLeast();
        self::assertTrue(preg_replace($sef, '<body>$1</body>', $page) !== null, 'the raised limit lets it through');
    }
}
