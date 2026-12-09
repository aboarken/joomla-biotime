<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAway;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use PHPUnit\Framework\TestCase;

/**
 * A leave request's punches and duration (1.3.20; 1.3.27: every punch with its date, time and
 * device, no Left and Back).
 */
final class LeaveAwayTest extends TestCase
{
    private const PUNCHES = [
        ['date' => '2026-12-14', 'time' => '07:28', 'device' => 'Main Gate'],
        ['date' => '2026-12-14', 'time' => '10:05', 'device' => 'Biometric - Gym'],
        ['date' => '2026-12-15', 'time' => '07:30', 'device' => ''],
    ];

    public function testEveryPunchIsShownWithItsDateTimeAndDevice(): void
    {
        self::assertSame(self::PUNCHES, LeaveAway::punches(['status' => LeaveReader::PENDING, 'punches' => self::PUNCHES]));
        self::assertSame(self::PUNCHES, LeaveAway::punches(['status' => LeaveReader::APPROVED, 'punches' => self::PUNCHES]));
        self::assertSame([], LeaveAway::punches(['punches' => null]), 'not read');
        self::assertSame([], LeaveAway::punches(['punches' => [['time' => '07:00'], 'x']]), 'only whole punches');
    }

    /** 1.3.23: a rejected or revoked request was never taken: no punches ("—"). */
    public function testARejectedOrRevokedRequestShowsNoPunches(): void
    {
        foreach ([LeaveReader::REJECTED, LeaveReader::REVOKED] as $status) {
            self::assertSame([], LeaveAway::punches(['status' => $status, 'punches' => self::PUNCHES]));
        }
    }

    public function testPartOfADayIsUnderOneDayOnOneDate(): void
    {
        self::assertTrue(LeaveAway::isPart(['from' => '2026-12-14 10:00', 'to' => '2026-12-14 12:30', 'days' => 0.31]));
        self::assertFalse(LeaveAway::isPart(['from' => '2026-11-24 08:00', 'to' => '2026-11-24 16:00', 'days' => 1.0]), 'ZKBioTime\'s whole day 08:00-16:00');
        self::assertFalse(LeaveAway::isPart(['from' => '2026-12-14 00:00', 'to' => '2026-12-15 23:59', 'days' => 2.0]));
    }

    public function testTheDurationIsHoursForPartOfADayElseDays(): void
    {
        self::assertSame(['minutes', 150.0], LeaveAway::duration(['from' => '2026-12-08 13:00', 'to' => '2026-12-08 15:30', 'days' => 0.31]), 'Early Leave 13:00-15:30');
        self::assertSame(['minutes', 300.0], LeaveAway::duration(['from' => '2026-12-08 08:00', 'to' => '2026-12-08 13:00', 'days' => 0.63]));
        self::assertSame(['days', 1.0], LeaveAway::duration(['from' => '2026-12-01 04:00', 'to' => '2026-12-01 21:00', 'days' => 1]), 'a whole day stored with times');
        self::assertSame(['days', 5.0], LeaveAway::duration(['from' => '2026-12-13 00:00', 'to' => '2026-12-17 23:59', 'days' => 5.0]));
        self::assertNull(LeaveAway::duration(['from' => null, 'to' => null, 'days' => null]));
    }
}
