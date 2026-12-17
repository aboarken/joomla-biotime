<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The days of the week the Manager Dashboard and its report show (1.3.39, "Days shown"): ISO
 * weekdays, 1 = Monday … 7 = Sunday. None or nothing valid chosen: every day.
 */
final class WeekdaySelection
{
    public const ALL = [1, 2, 3, 4, 5, 6, 7];

    /**
     * From a form (['1', '2']) or a link ("1,2"): the weekdays chosen, in order, or every day.
     *
     * @param string|array<mixed>|null $value
     *
     * @return list<int>
     */
    public static function parse(string|array|null $value): array
    {
        $items = \is_array($value) ? $value : explode(',', (string) $value);
        $days  = [];

        foreach ($items as $item) {
            $item = \is_scalar($item) ? trim((string) $item) : '';

            if (preg_match('/^[1-7]$/', $item) === 1) {
                $days[(int) $item] = (int) $item;
            }
        }

        ksort($days);

        return $days === [] ? self::ALL : array_values($days);
    }

    /** Whether every day is shown. */
    public static function isAll(array $days): bool
    {
        return $days === self::ALL;
    }

    /** For a link: "1,2,3,4,7", or '' when every day is shown. */
    public static function query(array $days): string
    {
        return self::isAll($days) ? '' : implode(',', $days);
    }

    /** Whether the date ("Y-m-d") falls on one of the days shown. */
    public static function includes(array $days, string $date): bool
    {
        return \in_array((int) (new \DateTimeImmutable($date))->format('N'), $days, true);
    }
}
