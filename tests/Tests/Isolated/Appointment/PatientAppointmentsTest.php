<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Gabriel Barbosa <https://github.com/gabebarbosa>
 * @copyright Copyright (c) 2026 Gabriel Barbosa <https://github.com/gabebarbosa>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use DateTimeImmutable;
use DateTimeZone;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\PatientAppointments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PatientAppointmentsTest extends TestCase
{
    private const TODAY = '2026-12-26';

    /**
     * @param array{start: string, end: ?string, duration: int, visitList?: int} $times
     */
    #[Test]
    #[DataProvider('todaysAppointmentProvider')]
    public function testTodaysAppointmentIsListedOnOneSideOfNow(array $times, bool $isUpcoming): void
    {
        $lists = $this->listsAt('10:00:00', [self::row(
            1,
            self::TODAY,
            $times['start'],
            $times['end'],
            $times['duration'],
            $times['visitList'] ?? 0
        )]);

        $this->assertSame($isUpcoming ? [1] : [], self::ids($lists->upcoming(7, 10)));
        $this->assertSame($isUpcoming ? [] : [1], self::ids($lists->past(7, 10)));
    }

    /**
     * @return array<string, array{array{start: string, end: ?string, duration: int, visitList?: int}, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function todaysAppointmentProvider(): array
    {
        return [
            'over since the morning' => [['start' => '01:00:00', 'end' => '01:15:00', 'duration' => 900], false],
            'ends right now' => [['start' => '09:45:00', 'end' => '10:00:00', 'duration' => 900], false],
            'under way' => [['start' => '09:50:00', 'end' => '10:05:00', 'duration' => 900], true],
            'still to come' => [['start' => '14:00:00', 'end' => '14:15:00', 'duration' => 900], true],
            'no length, start passed' => [['start' => '09:00:00', 'end' => null, 'duration' => 0], false],
            'end time without a duration' => [['start' => '09:00:00', 'end' => '11:00:00', 'duration' => 0], true],
            'runs past midnight' => [['start' => '09:00:00', 'end' => '01:00:00', 'duration' => 57600], true],
            'all day' => [['start' => '00:00:00', 'end' => null, 'duration' => 86400], true],
            'untimed on a visit list' => [['start' => '08:00:00', 'end' => '08:00:00', 'duration' => 0, 'visitList' => 1], true],
        ];
    }

    #[Test]
    public function testOtherDaysSplitByDateWhateverTheirTime(): void
    {
        $lists = $this->listsAt('10:00:00', [
            self::row(1, '2026-12-25', '23:00:00', '23:15:00', 900),
            self::row(2, '2026-12-27', '01:00:00', '01:15:00', 900),
        ]);

        $this->assertSame([2], self::ids($lists->upcoming(7, 10)));
        $this->assertSame([1], self::ids($lists->past(7, 10)));
    }

    #[Test]
    public function testAnAppointmentThatIsOverDoesNotTakeAnUpcomingPlace(): void
    {
        $asked = null;
        $rows = [
            self::row(1, self::TODAY, '01:00:00', '01:15:00', 900),
            self::row(4, '2026-12-28', '09:00:00', '09:15:00', 900),
            self::row(3, '2026-12-27', '15:00:00', '15:15:00', 900),
            self::row(2, '2026-12-27', '09:00:00', '09:15:00', 900),
        ];
        $lists = new PatientAppointments(
            function (string $from, ?string $to, int $pid, int $perSeries) use (&$asked, $rows): array {
                $asked = [$from, $to, $pid, $perSeries];
                return $rows;
            },
            static fn(int $pid, string $upTo): ?string => null,
            self::clockAt('10:00:00')
        );

        $this->assertSame([2, 3], self::ids($lists->upcoming(7, 2)));
        // One more date of each repeating appointment than the list holds.
        $this->assertSame([self::TODAY, null, 7, 3], $asked);
    }

    #[Test]
    public function testPastKeepsTheLatestInEitherOrder(): void
    {
        $lists = $this->listsAt('10:00:00', [
            self::row(1, '2024-01-10', '09:00:00', '09:15:00', 900),
            self::row(2, '2026-12-20', '09:00:00', '09:15:00', 900),
            self::row(3, '2026-12-20', '15:00:00', '15:15:00', 900),
            self::row(4, self::TODAY, '08:00:00', '08:15:00', 900),
        ]);

        $this->assertSame([2, 3, 4], self::ids($lists->past(7, 3)));
        $this->assertSame([4, 2, 3], self::ids($lists->past(7, 3, true)));
        // The one from 2024 is several search windows back.
        $this->assertSame([1, 2, 3, 4], self::ids($lists->past(7, 10)));
    }

    #[Test]
    public function testAListOfNoneIsEmpty(): void
    {
        $lists = $this->listsAt('10:00:00', [
            self::row(1, '2026-12-25', '09:00:00', '09:15:00', 900),
            self::row(2, '2026-12-27', '09:00:00', '09:15:00', 900),
        ]);

        $this->assertSame([], $lists->upcoming(7, 0));
        $this->assertSame([], $lists->past(7, 0));
        $this->assertSame([], $this->listsAt('10:00:00', [])->past(7, 10));
    }

    #[Test]
    public function testWithoutAPatientNothingIsFetched(): void
    {
        $lists = new PatientAppointments(
            static fn(string $from, ?string $to, int $pid, int $perSeries): array => self::fail('Appointments were fetched'),
            static fn(int $pid, string $upTo): ?string => self::fail('The first date was fetched'),
            self::clockAt('10:00:00')
        );

        $this->assertSame([], $lists->upcoming(0, 10));
        $this->assertSame([], $lists->past(0, 10));
    }

    /**
     * The lists over rows held in memory, fetched by date as the calendar does.
     *
     * @param list<array<string, int|string|null>> $rows
     */
    private function listsAt(string $time, array $rows): PatientAppointments
    {
        return new PatientAppointments(
            static fn(string $from, ?string $to, int $pid, int $perSeries): array => array_values(array_filter(
                $rows,
                static fn(array $row): bool => $row['pc_eventDate'] >= $from && ($to === null || $row['pc_eventDate'] <= $to)
            )),
            static function (int $pid, string $upTo) use ($rows): ?string {
                $dates = array_filter(
                    array_column($rows, 'pc_eventDate'),
                    static fn(mixed $date): bool => is_string($date) && $date <= $upTo
                );
                return $dates === [] ? null : min($dates);
            },
            self::clockAt($time)
        );
    }

    private static function clockAt(string $time): FrozenClock
    {
        return new FrozenClock(new DateTimeImmutable(
            self::TODAY . ' ' . $time,
            new DateTimeZone(date_default_timezone_get())
        ));
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function row(
        int $id,
        string $date,
        string $start,
        ?string $end,
        int $duration,
        int $visitList = 0,
    ): array {
        return [
            'pc_eid' => $id,
            'pc_eventDate' => $date,
            'pc_startTime' => $start,
            'pc_endTime' => $end,
            'pc_duration' => $duration,
            'pc_visit_list' => $visitList,
        ];
    }

    /**
     * @param list<array<string, mixed>> $appointments
     * @return list<mixed>
     */
    private static function ids(array $appointments): array
    {
        return array_column($appointments, 'pc_eid');
    }
}
