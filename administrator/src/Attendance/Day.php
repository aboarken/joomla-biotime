<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Administrator\Attendance;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects


/**
 * One calendar day of one employee: the punches, check-in and check-out, the day's status and
 * read-only exceptions. Values ZKBioTime did not provide are null and shown as "—".
 *
 * Status: holiday, leave (other) or day off (rest) as ZKBioTime calculated it; otherwise the portal
 * tells it from the punches (see AttendanceService::dayStatus()): present (any punch; with the
 * "Missing Punch" tag when the check-in or check-out is missing, see missingPunch()), checked in
 * (today), absent (a past working day without any punch) or weekend (a weekend day without
 * punches).
 */
final class Day
{
    /** Statuses only the portal sets (when ZKBioTime gives no calculated status). */
    public const STATUS_WEEKEND    = 'weekend';
    public const STATUS_CHECKED_IN = 'checked_in';
    public const STATUS_CHECKED_OUT = 'checked_out';

    /** Every status a day can have (ZKBioTime's statuses plus the portal's own). */
    public const STATUSES = ['present', 'late', 'early', 'absent', 'holiday', 'rest', 'incomplete', 'other', self::STATUS_WEEKEND, self::STATUS_CHECKED_IN, self::STATUS_CHECKED_OUT];

    /** Statuses that count as attended. */
    public const ATTENDED = ['present', 'late', 'early', 'incomplete', self::STATUS_CHECKED_IN, self::STATUS_CHECKED_OUT];

    public const EX_MISSING_IN    = 'missing_check_in';
    public const EX_MISSING_OUT   = 'missing_check_out';
    public const EX_DUPLICATE     = 'duplicate';
    public const EX_LATE          = 'late';
    public const EX_EARLY         = 'early';
    public const EX_NO_SCHEDULE   = 'missing_schedule';

    public const EXCEPTIONS = [self::EX_MISSING_IN, self::EX_MISSING_OUT, self::EX_DUPLICATE, self::EX_LATE, self::EX_EARLY, self::EX_NO_SCHEDULE];

    /** Seconds within which two punches count as a duplicate. */
    public const DUPLICATE_SECONDS = 60;

    /** @var list<string> */
    public array $exceptions = [];

    /**
     * @param list<Punch> $punches  in time order
     * @param bool        $hasRow   ZKBioTime's database has a row (schedule or calculation) for this date
     */
    public function __construct(
        public readonly string $date,
        public readonly array $punches,
        public readonly bool $hasRow,
        public readonly ?string $schedule,
        public readonly ?string $schedStart,
        public readonly ?string $schedEnd,
        public readonly ?string $break,
        public readonly ?string $scheduleNote,
        public readonly ?string $checkIn,
        public readonly ?string $checkOut,
        public readonly bool $checkFromPunches,
        public readonly ?int $late,
        public readonly ?int $early,
        public readonly ?int $worked,
        public readonly ?string $status,
        public readonly ?string $statusRaw,
        public readonly bool $weekend = false,
        public readonly bool $statusFromPunches = false,
        /** A leave on this date, whole day or part of it (1.3.49): no Early or Late Overtime. */
        public readonly bool $onLeave = false
    ) {
    }

    /**
     * The employee punched but the check-in or the check-out is missing ("Missing Punch"). Not
     * today while checked in: the check-out may still come.
     */
    public function missingPunch(): bool
    {
        if ($this->punches === [] && $this->checkIn === null && $this->checkOut === null) {
            return false;
        }

        if ($this->status === self::STATUS_CHECKED_IN) {
            return false;
        }

        return $this->checkIn === null || $this->checkOut === null;
    }

    /** Missing Punch because the check-in (the morning punch) is missing. */
    public function missingMorning(): bool
    {
        return $this->missingPunch() && $this->checkIn === null;
    }

    /** Missing Punch because the check-out (the afternoon punch) is missing. */
    public function missingAfternoon(): bool
    {
        return $this->missingPunch() && $this->checkOut === null;
    }

    /** A weekend day on which the employee punched (the weekend tag is then not shown). */
    public function workedOnWeekend(): bool
    {
        return $this->weekend && $this->punches !== [];
    }

    /**
     * Minutes from check-in to check-out, both as recorded; null unless both exist and the
     * check-out is later. This is the time between the two punches, not ZKBioTime's worked hours.
     */
    public function span(): ?int
    {
        if ($this->checkIn === null || $this->checkOut === null) {
            return null;
        }

        $seconds = self::seconds($this->checkOut) - self::seconds($this->checkIn);

        return $seconds > 0 ? intdiv($seconds, 60) : null;
    }

    /**
     * Early Overtime (1.3.48): minutes from the check-in to the start of the day's schedule, e.g.
     * check-in 07:00 for a 07:30 start = 30. Only on a day with a schedule and with both the
     * check-in and the check-out, and without leave (1.3.49); otherwise null (not calculated).
     */
    public function earlyOvertime(): ?int
    {
        if (!$this->overtimeCounted()) {
            return null;
        }

        return max(0, intdiv(self::seconds((string) $this->schedStart) - self::seconds((string) $this->checkIn), 60));
    }

    /**
     * Late Overtime (1.3.48): minutes from the end of the day's schedule to the check-out, e.g.
     * check-out 16:00 for a 15:30 end = 30. Same conditions as earlyOvertime().
     */
    public function lateOvertime(): ?int
    {
        if (!$this->overtimeCounted()) {
            return null;
        }

        return max(0, intdiv(self::seconds((string) $this->checkOut) - self::seconds((string) $this->schedEnd), 60));
    }

    /** A schedule start and end, a check-in and a check-out: only then is overtime calculated. */
    private function overtimeCounted(): bool
    {
        // Not a schedule that ends after midnight (1.3.50): its morning punch is the end of the
        // night before, which counted as hours of Early Overtime.
        return !$this->onLeave && $this->schedStart !== null && $this->schedEnd !== null && $this->checkIn !== null && $this->checkOut !== null
            && self::seconds($this->schedEnd) > self::seconds($this->schedStart);
    }

    /** The punch recorded at this time ("HH:MM:SS"), e.g. the one behind the check-in. */
    public function punchAt(?string $time): ?Punch
    {
        foreach ($time === null ? [] : $this->punches as $punch) {
            if ($punch->time === $time) {
                return $punch;
            }
        }

        return null;
    }

    public static function seconds(string $his): int
    {
        [$h, $m, $s] = array_map('intval', explode(':', $his . ':00:00'));

        return $h * 3600 + $m * 60 + $s;
    }

    public function weekday(): int
    {
        return (int) (new \DateTimeImmutable($this->date))->format('N');
    }

    public function hasData(): bool
    {
        return $this->hasRow || $this->punches !== [];
    }

    /**
     * Read-only exceptions from the values above. Nothing is corrected.
     *
     * @param bool $dailyConfigured ZKBioTime has a schedule or calculation row for the date, so a
     *                              missing schedule is worth noting
     * @param bool $isPast          the day is over (no "missing check-out" before that)
     */
    public function detectExceptions(bool $dailyConfigured, bool $isPast): void
    {
        $ex = [];

        if ($this->checkIn === null && $this->checkOut !== null) {
            $ex[] = self::EX_MISSING_IN;
        }

        if ($isPast && $this->checkIn !== null && $this->checkOut === null) {
            $ex[] = self::EX_MISSING_OUT;
        }

        for ($i = 1; $i < \count($this->punches); $i++) {
            if ($this->punches[$i]->seconds() - $this->punches[$i - 1]->seconds() < self::DUPLICATE_SECONDS) {
                $ex[] = self::EX_DUPLICATE;

                break;
            }
        }

        if (($this->late ?? 0) > 0 || $this->status === 'late') {
            $ex[] = self::EX_LATE;
        }

        if (($this->early ?? 0) > 0 || $this->status === 'early') {
            $ex[] = self::EX_EARLY;
        }

        if ($dailyConfigured && $this->schedule === null && ($this->punches !== [] || $this->checkIn !== null)) {
            $ex[] = self::EX_NO_SCHEDULE;
        }

        $this->exceptions = $ex;
    }
}
