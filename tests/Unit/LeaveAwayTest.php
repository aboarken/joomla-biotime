<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Attendance\LeaveAway;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveReader;
use PHPUnit\Framework\TestCase;

/**
 * When an employee left and came back on a leave (1.3.20): not the morning (first) nor the
 * going-home (last) punch; the punch nearest the leave's start, then the next one.
 */
final class LeaveAwayTest extends TestCase
{
    /** @return array{0: ?string, 1: ?string, 2: int, 3: int, 4: bool, 5: bool} left, back, early, late, noLeft, noReturn */
    private static function away(array $times, string $start = '10:00', string $end = '12:30'): array
    {
        $d = LeaveAway::part('2026-12-14', $times, $start, $end);

        return [$d['left'], $d['back'], $d['early'], $d['late'], $d['noLeft'], $d['noReturn']];
    }

    public function testLeftAndBackAreThePunchesBetweenArrivingAndGoingHome(): void
    {
        self::assertSame(['10:05', '12:25', 0, 0, false, false], self::away(['07:28', '10:05', '12:25', '15:30']), 'on time');
        self::assertSame(['09:40', '12:45', 20, 15, false, false], self::away(['07:28', '09:40', '12:45', '15:30']), 'left early, back late');
        // A punch at lunch before the leave: the one nearest the leave's start is when they left.
        self::assertSame(['10:02', '12:31', 0, 1, false, false], self::away(['07:28', '08:15', '10:02', '12:31', '15:30']));
    }

    public function testMissingPunchesAreFlagged(): void
    {
        self::assertSame([null, null, 0, 0, true, false], self::away(['07:28', '15:30']), 'no punch on leaving');
        self::assertSame(['10:05', null, 0, 0, false, true], self::away(['07:28', '10:05', '15:30']), 'no punch on return');
        self::assertSame([null, null, 0, 0, false, false], self::away([]), 'no punches at all: nothing to say');
    }

    public function testALeaveAtTheStartOrTheEndOfTheDay(): void
    {
        // 07:00-09:00: they arrive after the leave; their first punch is when they came.
        self::assertSame([null, '09:10', 0, 10, false, false], self::away(['09:10', '15:30'], '07:00', '09:00'));
        // 13:00-15:30 (early leave): they go home during it; their last punch is when they left.
        self::assertSame(['12:50', null, 10, 0, false, false], self::away(['07:28', '12:50'], '13:00', '15:30'));
    }

    public function testWholeDaysShowAnyPunchesAndPartDaysAreRead(): void
    {
        $request = ['from' => '2026-12-14 10:00', 'to' => '2026-12-14 12:30', 'days' => 0.31, 'punches' => [['date' => '2026-12-14', 'times' => ['07:28', '10:05', '12:25', '15:30']]]];
        $day     = LeaveAway::days($request)[0];
        self::assertSame([LeaveAway::PART, '10:05', '12:25'], [$day['kind'], $day['left'], $day['back']]);

        $whole = ['from' => '2026-12-14 00:00', 'to' => '2026-12-15 23:59', 'days' => 2.0, 'punches' => [['date' => '2026-12-15', 'times' => ['07:30']]]];
        self::assertSame([LeaveAway::WHOLE, ['07:30']], [LeaveAway::days($whole)[0]['kind'], LeaveAway::days($whole)[0]['times']]);

        self::assertSame([], LeaveAway::days(['punches' => null]), 'not read');

        // Part of a day: under one day on one date. ZKBioTime's whole day 08:00-16:00 (1 day) is not.
        self::assertTrue(LeaveAway::isPart($request));
        self::assertFalse(LeaveAway::isPart(['from' => '2026-11-24 08:00', 'to' => '2026-11-24 16:00', 'days' => 1.0]));
        self::assertFalse(LeaveAway::isPart($whole));
    }

    public function testTheDurationIsHoursForPartOfADayElseDays(): void
    {
        self::assertSame(['minutes', 150.0], LeaveAway::duration(['from' => '2026-12-08 13:00', 'to' => '2026-12-08 15:30', 'days' => 0.31]), 'Early Leave 13:00-15:30');
        self::assertSame(['minutes', 300.0], LeaveAway::duration(['from' => '2026-12-08 08:00', 'to' => '2026-12-08 13:00', 'days' => 0.63]));
        self::assertSame(['days', 1.0], LeaveAway::duration(['from' => '2026-12-01 04:00', 'to' => '2026-12-01 21:00', 'days' => 1]), 'a whole day stored with times');
        self::assertSame(['days', 5.0], LeaveAway::duration(['from' => '2026-12-13 00:00', 'to' => '2026-12-17 23:59', 'days' => 5.0]));
        self::assertNull(LeaveAway::duration(['from' => null, 'to' => null, 'days' => null]));
    }

    public function testTheIdShowsADotWhenThePunchesNeedALook(): void
    {
        $part = static fn (array $times): array => ['from' => '2026-12-14 10:00', 'to' => '2026-12-14 12:30', 'days' => 0.31, 'punches' => [['date' => '2026-12-14', 'times' => $times]]];

        self::assertFalse(LeaveAway::hasWarning($part(['07:28', '10:05', '12:25', '15:30'])), 'left and back on time');
        self::assertTrue(LeaveAway::hasWarning($part(['07:28', '10:05', '12:45', '15:30'])), 'back late');
        self::assertTrue(LeaveAway::hasWarning($part(['07:28', '15:30'])), 'no punch on leaving');
        self::assertFalse(LeaveAway::hasWarning($part([]) + ['punches' => []]), 'no punches');
        self::assertTrue(LeaveAway::hasWarning(['from' => '2026-12-14 00:00', 'to' => '2026-12-14 23:59', 'days' => 1.0, 'punches' => [['date' => '2026-12-14', 'times' => ['07:30']]]]), 'punched on a whole leave day');
        self::assertFalse(LeaveAway::hasWarning(['punches' => null]), 'not read');
    }

    /** 1.3.23: a rejected or revoked request was never taken: no punches ("—") and no dot. */
    public function testARejectedOrRevokedRequestShowsNoPunchesAndNoDot(): void
    {
        $late = ['from' => '2026-12-14 10:00', 'to' => '2026-12-14 12:30', 'days' => 0.31, 'punches' => [['date' => '2026-12-14', 'times' => ['07:28', '10:05', '12:45', '15:30']]]];

        foreach ([LeaveReader::REJECTED, LeaveReader::REVOKED] as $status) {
            self::assertSame([], LeaveAway::days($late + ['status' => $status]));
            self::assertFalse(LeaveAway::hasWarning($late + ['status' => $status]));
        }

        foreach ([LeaveReader::PENDING, LeaveReader::APPROVED] as $status) {
            self::assertTrue(LeaveAway::hasWarning($late + ['status' => $status]), 'pending and approved are checked');
        }
    }
}
