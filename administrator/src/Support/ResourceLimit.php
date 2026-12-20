<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Support;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * PHP's memory and time limits for the Manager Dashboard's large reads (1.3.44: up to 600
 * employees for any period, up to a year). Raised for that request only, never lowered.
 *
 * Measured: 300 employees × 31 days (9300 cells) took about 160 MB and 10 seconds as a PDF;
 * the limits leave room for that per cell and never go below what was used before.
 */
final class ResourceLimit
{
    /** Memory the PDF of one employee-day takes, with room to spare (160 MB / 9300 cells ≈ 17 KB). */
    public const PDF_BYTES_PER_CELL = 24 * 1024;

    /** Memory one employee-day takes on the page (its days, cache and totals), with room to spare. */
    public const PAGE_BYTES_PER_CELL = 8 * 1024;

    /** Memory for a page reading $cells employee-days: at least 256 MB. */
    public static function pageBytes(int $cells): int
    {
        return max(256 * 1024 * 1024, $cells * self::PAGE_BYTES_PER_CELL);
    }

    /** Time for a page reading $cells employee-days: at least 120 seconds (about 1 s per 200 cells). */
    public static function pageSeconds(int $cells): int
    {
        return max(120, intdiv($cells, 200));
    }

    /** Memory for a PDF report of $cells employee-days: at least 512 MB. */
    public static function pdfBytes(int $cells): int
    {
        return max(512 * 1024 * 1024, $cells * self::PDF_BYTES_PER_CELL);
    }

    /** Time for a PDF report of $cells employee-days: at least 180 seconds (about 1 s per 25 cells). */
    public static function pdfSeconds(int $cells): int
    {
        return max(180, intdiv($cells, 25));
    }

    /** Raises PHP's memory limit to $bytes when it is lower (never lowers it; -1 means none). */
    public static function atLeastMemory(int $bytes): void
    {
        $current = trim((string) ini_get('memory_limit'));

        if ($current === '-1' || self::bytes($current) >= $bytes) {
            return;
        }

        @ini_set('memory_limit', (string) $bytes);
    }

    /** Lets the request run $seconds more (where the host allows it). */
    public static function atLeastTime(int $seconds): void
    {
        $current = (int) ini_get('max_execution_time');

        if ($current !== 0 && $current < $seconds && \function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }

    /** "512M", "1G", "1048576" → bytes. */
    public static function bytes(string $value): int
    {
        $value  = trim($value);
        $number = (int) $value;

        return $number * match (strtolower(substr($value, -1))) {
            'g'     => 1024 ** 3,
            'm'     => 1024 ** 2,
            'k'     => 1024,
            default => 1,
        };
    }
}
