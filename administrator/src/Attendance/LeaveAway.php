<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;

/**
 * When an employee left and came back on a leave (1.3.20), from their punches that day, so an
 * approver sees it next to the request (My Approvals) and the employee on My Leaves.
 *
 * Part of a day (less than one day, From and To on one date):
 *  - the day's first punch (arriving in the morning) and last punch (going home) are not the
 *    leave; of the punches in between, the one nearest the leave's start is when they **left**,
 *    and the next one is when they **came back**;
 *  - a leave from the start of the day (they arrive after it): the first punch is when they came;
 *  - a leave to the end of the day (they go home before its end): the last punch is when they left;
 *  - compared with the approved time: left early (minutes before From), back late (minutes after
 *    To), no punch on leaving, no punch on return.
 * Whole days: the punches of any leave day are shown (they punched while on leave).
 */
final class LeaveAway
{
    public const PART = 'part';

    public const WHOLE = 'whole';

    /**
     * A rejected or revoked request was never taken (1.3.23): no punches to check, no warning.
     */
    private const NOT_TAKEN = [LeaveReader::REJECTED, LeaveReader::REVOKED];

    /**
     * @param array<string, mixed> $request LeaveReader's request: 'from', 'to' ("Y-m-d H:i"), 'days', 'punches', 'status'
     *
     * @return list<array{date: string, times: list<string>, kind: string, left: ?string, back: ?string, early: int, late: int, noLeft: bool, noReturn: bool}>
     *         none for a rejected or revoked request (1.3.23)
     */
    public static function days(array $request): array
    {
        $punches = $request['punches'] ?? null;

        if (!\is_array($punches) || \in_array((int) ($request['status'] ?? 0), self::NOT_TAKEN, true)) {
            return [];
        }

        $from = (string) ($request['from'] ?? '');
        $to   = (string) ($request['to'] ?? '');
        $part = self::isPart($request);
        $out  = [];

        foreach ($punches as $day) {
            $times = array_values(array_map('strval', $day['times'] ?? []));
            $date  = (string) ($day['date'] ?? '');

            $out[] = $part && $date === substr($from, 0, 10)
                ? self::part($date, $times, substr($from, 11, 5), substr($to, 11, 5))
                : ['date' => $date, 'times' => $times, 'kind' => self::WHOLE, 'left' => null, 'back' => null, 'early' => 0, 'late' => 0, 'noLeft' => false, 'noReturn' => false];
        }

        return $out;
    }

    /**
     * Whether something in Left and Back needs a look (1.3.21: a dot on the request's ID): left
     * early, back late, no punch on leaving or on return, or punches on a whole leave day.
     *
     * @param array<string, mixed> $request
     */
    public static function hasWarning(array $request): bool
    {
        foreach (self::days($request) as $d) {
            if ($d['kind'] === self::WHOLE || $d['early'] > 0 || $d['late'] > 0 || $d['noLeft'] || $d['noReturn']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the leave is part of one day (less than a day, From and To on one date), else whole days.
     *
     * @param array<string, mixed> $request
     */
    public static function isPart(array $request): bool
    {
        $from = (string) ($request['from'] ?? '');

        return $from !== '' && substr($from, 0, 10) === substr((string) ($request['to'] ?? ''), 0, 10) && (float) ($request['days'] ?? 1) < 1;
    }

    /**
     * How long the leave is, for its Duration (1.3.20): part of a day in minutes (From to To),
     * else in days (ZKBioTime's leave_day); null when unknown.
     *
     * @param array<string, mixed> $request
     *
     * @return array{0: string, 1: float}|null ['minutes', 150.0] or ['days', 2.0]
     */
    public static function duration(array $request): ?array
    {
        if (self::isPart($request)) {
            $minutes = self::minutes(substr((string) $request['to'], 11, 5)) - self::minutes(substr((string) $request['from'], 11, 5));

            if ($minutes > 0) {
                return ['minutes', (float) $minutes];
            }
        }

        return is_numeric($request['days'] ?? null) ? ['days', (float) $request['days']] : null;
    }

    /**
     * @param list<string> $times "H:i", in order
     *
     * @return array{date: string, times: list<string>, kind: string, left: ?string, back: ?string, early: int, late: int, noLeft: bool, noReturn: bool}
     */
    public static function part(string $date, array $times, string $start, string $end): array
    {
        $s     = self::minutes($start);
        $e     = self::minutes($end);
        $mins  = array_map([self::class, 'minutes'], $times);
        $n     = \count($mins);
        $left  = null;
        $back  = null;
        $needs = ['left' => true, 'back' => true];

        if ($n > 0 && $mins[0] >= $s) {
            // The leave starts the day: they arrive after it; the first punch is when they came.
            $needs['left'] = false;
            $back          = 0;
        } elseif ($n > 0 && $mins[$n - 1] <= $e) {
            // The leave ends the day: they go home during it; the last punch is when they left.
            $needs['back'] = false;
            $left          = $n - 1;
        } elseif ($n >= 3) {
            // In between: not the first (arriving) nor the last (going home) punch.
            $middle = range(1, $n - 2);
            usort($middle, static fn (int $a, int $b): int => [abs($mins[$a] - $s), $a] <=> [abs($mins[$b] - $s), $b]);
            $left = $middle[0];
            $back = $left + 1 <= $n - 2 ? $left + 1 : null;
        }

        $leftAt = $left !== null ? $mins[$left] : null;
        $backAt = $back !== null ? $mins[$back] : null;

        return [
            'date'     => $date,
            'times'    => $times,
            'kind'     => self::PART,
            'left'     => $left !== null ? $times[$left] : null,
            'back'     => $back !== null ? $times[$back] : null,
            'early'    => $leftAt !== null && $leftAt < $s ? $s - $leftAt : 0,
            'late'     => $backAt !== null && $backAt > $e ? $backAt - $e : 0,
            'noLeft'   => $n > 0 && $needs['left'] && $left === null,
            'noReturn' => $n > 0 && $needs['back'] && $left !== null && $back === null,
        ];
    }

    private static function minutes(string $time): int
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : 0;
    }
}
