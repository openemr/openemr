<?php

/**
 * CalendarSlot Isolated Test
 *
 * A slot's length: none, or 0 or more, and nothing below that; and which lengths have an end
 * that can be stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OpenEMR\Appointment\Reschedule\CalendarSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarSlotTest extends TestCase
{
    public function testALengthOfNoneOrMoreIsKept(): void
    {
        $day = new DateTimeImmutable('2026-03-09');

        $this->assertNull((new CalendarSlot($day, '09:30', 7))->duration);
        $this->assertSame(0, (new CalendarSlot($day, '', 7, 0))->duration);
        $this->assertSame(CalendarSlot::LONGEST_DURATION, (new CalendarSlot($day, '00:00', 7, 3020399))->duration);
        $this->assertSame(90000, (new CalendarSlot($day, '09:30', 7, 90000))->duration);
        // Only a length that is saved is capped (by the endpoint): one that was shown is compared.
        $this->assertSame(3020400, (new CalendarSlot($day, '09:30', 7, 3020400))->duration);
    }

    /**
     * @return array<string, array{string, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endProvider(): array
    {
        // The end, counted from the start's midnight, is at most 838:59:59.
        return [
            'an hour' => ['09:30', 3600, true],
            '31 days' => ['09:30', 2678400, true],
            'the latest end from midnight' => ['00:00', 3020399, true],
            'a second past it from midnight' => ['00:00', 3020400, false],
            'the latest end from 9:30' => ['09:30', 2986199, true],
            'a second past it from 9:30' => ['09:30', 2986200, false],
            'the latest end from 23:59' => ['23:59', 2934059, true],
            'a second past it from 23:59' => ['23:59', 2934060, false],
            'no time' => ['', 3020399, true],
        ];
    }

    #[DataProvider('endProvider')]
    public function testAnEndFitsUpToTheLongestTimeThatCanBeStored(string $time, int $duration, bool $fits): void
    {
        $this->assertSame($fits, (new CalendarSlot(new DateTimeImmutable('2026-03-09'), $time, 7))->endFits($duration));
    }

    public function testAnEndIsCountedFromTheTimeAsItIsStoredOnADayThatSkipsIt(): void
    {
        // New York's clocks skip 02:30 that day, so as a moment it is 03:30; 02:30 is saved.
        $slot = new CalendarSlot(new DateTimeImmutable('2026-03-08', new DateTimeZone('America/New_York')), '02:30', 7);

        $this->assertTrue($slot->endFits(3011399));
        $this->assertFalse($slot->endFits(3011400));
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lengthOutOfRangeProvider(): array
    {
        return [
            'negative' => [-1],
            'very negative' => [PHP_INT_MIN],
        ];
    }

    #[DataProvider('lengthOutOfRangeProvider')]
    public function testALengthOutOfRangeIsRefused(int $duration): void
    {
        $this->expectException(DomainException::class);

        new CalendarSlot(new DateTimeImmutable('2026-03-09'), '09:30', 7, $duration);
    }
}
