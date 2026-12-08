<?php

/**
 * @license GNU General Public License version 2 or later
 */

namespace BiotimePortal\Component\Biotime\Tests\Unit;

use BiotimePortal\Component\Biotime\Administrator\Database\LeaveActionException;
use BiotimePortal\Component\Biotime\Administrator\Database\LeaveRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Request Leave (1.3.20): what the employee typed, checked and turned into what ZKBioTime stores.
 * Today is Tuesday 8 December 2026; Friday and Saturday are the weekend.
 */
final class LeaveRequestTest extends TestCase
{
    private static function from(string $from, string $to = '', string $fromTime = '', string $toTime = '', string $reason = '', int $type = 30): LeaveRequest
    {
        return LeaveRequest::from($type, $from, $to, $fromTime, $toTime, $reason, new \DateTimeZone('Asia/Riyadh'), [5, 6], '2026-12-08');
    }

    public function testWholeDaysRunFromMidnightToTheLastMinuteAndCountWorkingDaysOnly(): void
    {
        // Sunday 13 to Saturday 19 December: five working days.
        $leave = self::from('13-12-2026', '19-12-2026');
        self::assertSame('2026-12-13 00:00:00+03:00', $leave->start->format('Y-m-d H:i:sP'));
        self::assertSame('2026-12-19 23:59:00+03:00', $leave->end->format('Y-m-d H:i:sP'));
        self::assertSame(5.0, $leave->days);
        self::assertFalse($leave->partDay);

        // To left empty: one day.
        self::assertSame([1.0, '2026-12-14 23:59'], [self::from('2026-12-14')->days, self::from('2026-12-14')->end->format('Y-m-d H:i')]);
    }

    public function testPartOfADayIsItsHoursOverAnEightHourDay(): void
    {
        $leave = self::from('14-12-2026', '14-12-2026', '10:00', '12:30');
        self::assertSame(['2026-12-14 10:00', '2026-12-14 12:30', 0.31, true], [$leave->start->format('Y-m-d H:i'), $leave->end->format('Y-m-d H:i'), $leave->days, $leave->partDay]);
        self::assertSame(0.25, self::from('14-12-2026', '', '08:00', '10:00')->days, 'as ZKBioTime: 2 hours = 0.25');
        self::assertSame(1.0, self::from('14-12-2026', '', '07:00', '15:00')->days);
    }

    public function testTheReasonIsPlainTextAndShortened(): void
    {
        self::assertSame('Family visit', self::from('14-12-2026', reason: "  Family\x07<b>visit</b> ")->reason, 'no tags, control characters are spaces');
        self::assertSame(LeaveRequest::REASON_MAX, mb_strlen(self::from('14-12-2026', reason: str_repeat('é', 600))->reason));
    }

    /** @return iterable<string, array{0: string, 1: list<string|int>}> */
    public static function refused(): iterable
    {
        yield 'no leave type' => [LeaveActionException::BAD_TYPE, ['14-12-2026', '', '', '', '', 0]];
        yield 'no From date' => [LeaveActionException::BAD_DATES, ['']];
        yield 'not a date' => [LeaveActionException::BAD_DATES, ['31-02-2026']];
        yield 'To before From' => [LeaveActionException::BAD_DATES, ['15-12-2026', '14-12-2026']];
        yield 'more than 60 days' => [LeaveActionException::BAD_DATES, ['01-01-2027', '02-03-2027']];
        yield 'too long ago' => [LeaveActionException::BAD_DATES, ['01-09-2026']];
        yield 'too far ahead' => [LeaveActionException::BAD_DATES, ['10-12-2027']];
        yield 'one time only' => [LeaveActionException::BAD_DATES, ['14-12-2026', '', '10:00']];
        yield 'times over two dates' => [LeaveActionException::BAD_DATES, ['14-12-2026', '15-12-2026', '10:00', '12:00']];
        yield 'To time before From time' => [LeaveActionException::BAD_DATES, ['14-12-2026', '', '12:00', '10:00']];
        yield 'not a time' => [LeaveActionException::BAD_DATES, ['14-12-2026', '', '9am', '10:00']];
        yield 'weekend only' => [LeaveActionException::NO_WORKING_DAY, ['11-12-2026', '12-12-2026']];
        yield 'part of a weekend day' => [LeaveActionException::NO_WORKING_DAY, ['11-12-2026', '', '10:00', '12:00']];
    }

    /** @param list<string|int> $args */
    #[DataProvider('refused')]
    public function testWhatCannotBeRequestedIsRefused(string $kind, array $args): void
    {
        $this->expectException(LeaveActionException::class);

        try {
            self::from(...$args);
        } catch (LeaveActionException $e) {
            self::assertSame($kind, $e->getKind());

            throw $e;
        }
    }
}
