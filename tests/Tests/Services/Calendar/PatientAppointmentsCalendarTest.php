<?php

/**
 * A patient's upcoming and past lists over real calendar rows, with the clock set.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Gabriel Barbosa <https://github.com/gabebarbosa>
 * @copyright Copyright (c) 2026 Gabriel Barbosa <https://github.com/gabebarbosa>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\PatientAppointments;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

require_once __DIR__ . '/../../../../library/appointments.inc.php';

final class PatientAppointmentsCalendarTest extends TestCase
{
    private const TITLE = 'phpunit-patient-appointments';

    private int $pid;

    protected function setUp(): void
    {
        $this->pid = random_int(800_000_000, 899_999_999);
        ServiceContainer::override(ClockInterface::class, new FrozenClock(
            new DateTimeImmutable('2024-06-12 10:00:00', new DateTimeZone(date_default_timezone_get()))
        ));
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM openemr_postcalendar_events WHERE pc_pid = ? AND pc_title = ?',
            [(string) $this->pid, self::TITLE]
        );
    }

    #[Test]
    public function testTodaysAppointmentsSplitAtThePresentTime(): void
    {
        $this->insert('2024-06-12', '01:00:00', '01:15:00');
        $this->insert('2024-06-12', '14:00:00', '14:15:00');
        $this->insert('2024-06-11', '15:00:00', '15:15:00');

        $lists = PatientAppointments::fromCalendar();

        $this->assertSame(['2024-06-12 14:00:00'], self::starts($lists->upcoming($this->pid, 10)));
        $this->assertSame(
            ['2024-06-11 15:00:00', '2024-06-12 01:00:00'],
            self::starts($lists->past($this->pid, 10))
        );
        $this->assertSame(
            ['2024-06-12 01:00:00', '2024-06-11 15:00:00'],
            self::starts(fetchXPastAppts($this->pid, 10, '2'))
        );
    }

    #[Test]
    public function testARepeatingAppointmentThatIsOverTodayStillFillsTheUpcomingList(): void
    {
        // Every week on Wednesday, today included.
        $this->insert('2024-05-29', '08:00:00', '08:15:00', '2024-12-31');

        $lists = PatientAppointments::fromCalendar();

        $this->assertSame(
            ['2024-06-19 08:00:00', '2024-06-26 08:00:00'],
            self::starts($lists->upcoming($this->pid, 2))
        );
        $this->assertSame(
            ['2024-06-05 08:00:00', '2024-06-12 08:00:00'],
            self::starts($lists->past($this->pid, 2))
        );
    }

    /**
     * A 15 minute appointment, repeated every week when an end date is given.
     */
    private function insert(string $date, string $start, string $end, ?string $repeatUntil = null): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO openemr_postcalendar_events (
                pc_catid, pc_aid, pc_pid, pc_multiple, pc_title, pc_eventDate, pc_endDate,
                pc_startTime, pc_endTime, pc_duration, pc_recurrtype, pc_recurrspec
            )
            VALUES (9, 1, ?, 0, ?, ?, ?, ?, ?, 900, ?, ?)
            SQL,
            [
                (string) $this->pid,
                self::TITLE,
                $date,
                $repeatUntil,
                $start,
                $end,
                $repeatUntil === null ? 0 : 1,
                serialize([
                    'event_repeat_freq' => '1',
                    'event_repeat_freq_type' => '1',
                    'event_repeat_on_num' => '1',
                    'event_repeat_on_day' => '0',
                    'event_repeat_on_freq' => '0',
                    'exdate' => '',
                ]),
            ]
        );
    }

    /**
     * @param array<mixed> $appointments
     * @return list<string>
     */
    private static function starts(array $appointments): array
    {
        $starts = [];
        foreach ($appointments as $appointment) {
            self::assertIsArray($appointment);
            self::assertIsString($appointment['pc_eventDate']);
            self::assertIsString($appointment['pc_startTime']);
            $starts[] = $appointment['pc_eventDate'] . ' ' . $appointment['pc_startTime'];
        }
        return $starts;
    }
}
