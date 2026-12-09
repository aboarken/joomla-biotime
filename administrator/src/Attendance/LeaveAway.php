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
 * A leave request's punches and duration, for My Leaves and My Approvals.
 *
 * 1.3.27: the details list every punch on the leave's days with its date, time and device. The
 * guess of when the employee left and came back (Left and Back, 1.3.20), its warnings and the
 * red dot on the Leave ID are gone: the punches are shown as they are.
 */
final class LeaveAway
{
    /**
     * A rejected or revoked request was never taken (1.3.23): no punches to check, no warning.
     */
    private const NOT_TAKEN = [LeaveReader::REJECTED, LeaveReader::REVOKED];

    /**
     * The punches to show in a request's details (1.3.27: every punch, with its date, time and
     * device): none for a rejected or revoked request (1.3.23), nor when they could not be read.
     *
     * @param array<string, mixed> $request LeaveReader's request: 'punches', 'status'
     *
     * @return list<array{date: string, time: string, device: string}>
     */
    public static function punches(array $request): array
    {
        $punches = $request['punches'] ?? null;

        if (!\is_array($punches) || \in_array((int) ($request['status'] ?? 0), self::NOT_TAKEN, true)) {
            return [];
        }

        $out = [];

        foreach ($punches as $p) {
            if (\is_array($p) && isset($p['date'], $p['time'])) {
                $out[] = ['date' => (string) $p['date'], 'time' => (string) $p['time'], 'device' => (string) ($p['device'] ?? '')];
            }
        }

        return $out;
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

    private static function minutes(string $time): int
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : 0;
    }
}
