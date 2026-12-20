<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Support\ResourceLimit;
use PHPUnit\Framework\TestCase;

/** 1.3.44: memory and time for the Manager Dashboard's reads grow with employees × days. */
final class ResourceLimitTest extends TestCase
{
    private string $memory;

    protected function setUp(): void
    {
        $this->memory = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memory);
    }

    public function testTheLimitsGrowWithTheCellsAndNeverFallBelowTheOldOnes(): void
    {
        self::assertSame(512 * 1024 * 1024, ResourceLimit::pdfBytes(300 * 31), 'the old largest report: 512 MB as before');
        self::assertSame(512 * 1024 * 1024, ResourceLimit::pdfBytes(600 * 31), '600 × 31 days: still 512 MB');
        self::assertSame(600 * 366 * 24 * 1024, ResourceLimit::pdfBytes(600 * 366), 'a school year of 600');
        self::assertSame(180, ResourceLimit::pdfSeconds(100));
        self::assertSame(744, ResourceLimit::pdfSeconds(600 * 31));
        self::assertSame(256 * 1024 * 1024, ResourceLimit::pageBytes(100));
        self::assertSame(120, ResourceLimit::pageSeconds(100));
        self::assertSame(1098, ResourceLimit::pageSeconds(600 * 366), 'a school year of 600');
    }

    public function testTheMemoryLimitIsRaisedButNeverLowered(): void
    {
        self::assertSame(512 * 1024 * 1024, ResourceLimit::bytes('512M'));
        self::assertSame(1024 ** 3, ResourceLimit::bytes('1G'));

        ini_set('memory_limit', '1G');
        ResourceLimit::atLeastMemory(600 * 1024 * 1024);
        self::assertSame('1G', ini_get('memory_limit'), 'a higher limit is kept');

        ResourceLimit::atLeastMemory(2 * 1024 ** 3);
        self::assertSame((string) (2 * 1024 ** 3), ini_get('memory_limit'));
    }
}
