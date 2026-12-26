<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Database;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use BiotimePortal\Component\Biotime\Administrator\Attendance\DateRange;

/**
 * A leave request as typed on My Leaves (1.3.20, Request Leave), checked and turned into what
 * ZKBioTime 9.5 stores (att_leave): start and end time in the ZKBioTime server's time zone, and
 * the days (leave_day).
 *
 *  - Whole days (no times): from 00:00 on the first day to 23:59 on the last, as ZKBioTime stores
 *    them; the days are calendar days, weekend days included, as ZKBioTime counts them (1.3.21).
 *    Weekend days only are refused.
 *  - Part of a day (both times, one date): the hours divided by an 8-hour day, two decimals, as
 *    ZKBioTime stored 2 hours as 0.25 and 2½ hours as 0.31.
 */
final class LeaveRequest
{
    /** Hours of a working day, for the days of a part-day leave (ZKBioTime 9.5: 2 h = 0.25). */
    public const DAY_HOURS = 8;

    /** At most this many calendar days in one request. */
    public const MAX_DAYS = 60;

    /** How far back and ahead a leave may start (days from today). */
    public const PAST_DAYS = 90;

    public const FUTURE_DAYS = 365;

    public const REASON_MAX = 500;

    private function __construct(
        public readonly int $payCodeId,
        public readonly \DateTimeImmutable $start,
        public readonly \DateTimeImmutable $end,
        public readonly float $days,
        public readonly string $reason,
        public readonly bool $partDay
    ) {
    }

    /**
     * @param list<int>    $weekend ISO weekdays that are not working days (Settings::weekendDays())
     * @param list<string> $working dates (Y-m-d) of those weekdays that are working days of this
     *                              employee's own shift (1.3.45, e.g. staff who work on Saturdays)
     *
     * @throws LeaveActionException BAD_TYPE, REQUIRED, BAD_DATES or NO_WORKING_DAY
     */
    public static function from(int $payCodeId, string $fromDate, string $toDate, string $fromTime, string $toTime, string $reason, \DateTimeZone $zone, array $weekend, string $today, array $working = []): self
    {
        if ($payCodeId <= 0) {
            throw new LeaveActionException(LeaveActionException::BAD_TYPE);
        }

        $reason = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', strip_tags($reason)));
        $reason = mb_substr($reason, 0, self::REASON_MAX);

        // Every field is needed (1.3.21): both dates (the same one for part of a day) and the reason.
        if (trim($fromDate) === '' || trim($toDate) === '' || $reason === '') {
            throw new LeaveActionException(LeaveActionException::REQUIRED);
        }

        $first = DateRange::parse($fromDate);
        $last  = DateRange::parse($toDate);
        $times = [trim($fromTime), trim($toTime)];

        if ($first === null || $last === null || $last < $first) {
            throw new LeaveActionException(LeaveActionException::BAD_DATES);
        }

        $day   = new \DateTimeImmutable($today, $zone);
        $start = new \DateTimeImmutable($first, $zone);
        $end   = new \DateTimeImmutable($last, $zone);

        if (
            $start < $day->modify('-' . self::PAST_DAYS . ' days') || $end > $day->modify('+' . self::FUTURE_DAYS . ' days')
            || $start->diff($end)->days >= self::MAX_DAYS
        ) {
            throw new LeaveActionException(LeaveActionException::BAD_DATES);
        }

        // Part of a day: both times, on one date.
        if ($times !== ['', '']) {
            if ($first !== $last || !self::time($times[0]) || !self::time($times[1]) || $times[0] >= $times[1]) {
                throw new LeaveActionException(LeaveActionException::BAD_DATES);
            }

            if (self::isWeekend($start, $weekend, $working)) {
                throw new LeaveActionException(LeaveActionException::NO_WORKING_DAY);
            }

            $from    = new \DateTimeImmutable($first . ' ' . $times[0], $zone);
            $to      = new \DateTimeImmutable($first . ' ' . $times[1], $zone);
            $minutes = ($to->getTimestamp() - $from->getTimestamp()) / 60;

            return new self($payCodeId, $from, $to, min(1.0, max(0.01, round($minutes / (self::DAY_HOURS * 60), 2))), $reason, true);
        }

        // Calendar days, weekend days included, as ZKBioTime counts them (1.3.21: its own requests
        // on the server tested, e.g. 12 July – 1 August = 21). Only weekend days: refused.
        $days    = 0;
        $workday = false;

        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            $days++;
            $workday = $workday || !self::isWeekend($d, $weekend, $working);
        }

        if (!$workday) {
            throw new LeaveActionException(LeaveActionException::NO_WORKING_DAY);
        }

        return new self($payCodeId, $start, new \DateTimeImmutable($last . ' 23:59', $zone), (float) $days, $reason, false);
    }

    private static function time(string $value): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    /** A weekend day for this employee: a weekend weekday that is not one of their shift's working dates. */
    private static function isWeekend(\DateTimeImmutable $d, array $weekend, array $working): bool
    {
        return \in_array((int) $d->format('N'), $weekend, true) && !\in_array($d->format('Y-m-d'), $working, true);
    }
}
