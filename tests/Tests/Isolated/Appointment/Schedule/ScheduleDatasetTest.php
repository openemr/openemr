<?php

/**
 * Isolated ScheduleDataset Test
 *
 * The plain arrays a schedule template receives: the version, days grouped by date, the
 * appointment and patient keys, time labels in 12- and 24-hour form, and the patient details
 * left out when they weren't read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use DateTimeImmutable;
use DomainException;
use OpenEMR\Appointment\Schedule\ScheduleAppointment;
use OpenEMR\Appointment\Schedule\ScheduleDataset;
use OpenEMR\Appointment\Schedule\ScheduleNextAppointment;
use OpenEMR\Appointment\Schedule\SchedulePatient;
use OpenEMR\Appointment\Schedule\SchedulePatientDetails;
use OpenEMR\Appointment\Schedule\ScheduleProviderDay;
use OpenEMR\Appointment\Schedule\ScheduleStatus;
use OpenEMR\Appointment\Schedule\ScheduleVisitList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleDatasetTest extends TestCase
{
    private static function appointment(int $eid, string $start, ?int $order = null, ?SchedulePatientDetails $details = null): ScheduleAppointment
    {
        return new ScheduleAppointment(
            $eid,
            new DateTimeImmutable($start),
            $order,
            'Office Visit',
            new ScheduleStatus('-', 'None', ''),
            '',
            new SchedulePatient(10, 'P10', 'Doe', 'Jane', 'Q', $details),
            null,
        );
    }

    public function testDaysAreGroupedByDateWithTheirProviders(): void
    {
        $dataset = new ScheduleDataset(
            new DateTimeImmutable('2026-03-09'),
            new DateTimeImmutable('2026-03-10'),
            [
                new ScheduleProviderDay(new DateTimeImmutable('2026-03-09'), 7, 'Pat Provider', [self::appointment(1, '2026-03-09 08:00')]),
                new ScheduleProviderDay(new DateTimeImmutable('2026-03-09'), 8, 'Sam Provider', []),
                new ScheduleProviderDay(new DateTimeImmutable('2026-03-10'), 7, 'Pat Provider', []),
            ]
        );

        $data = $dataset->toArray(false);

        self::assertSame(ScheduleDataset::VERSION, $data['version']);
        self::assertSame('2026-03-09', $data['from']);
        self::assertSame('2026-03-10', $data['to']);
        self::assertSame(1, $data['appointmentCount']);
        self::assertSame(['2026-03-09', '2026-03-10'], array_column($data['days'], 'date'));
        self::assertSame([7, 8], array_column($data['days'][0]['providers'], 'id'));
        self::assertSame(1, $data['days'][0]['providers'][0]['appointmentCount']);
    }

    public function testWithoutEmptyDaysKeepsOnlyDaysWithPatients(): void
    {
        $monday = new DateTimeImmutable('2026-03-09');
        $tuesday = new DateTimeImmutable('2026-03-10');
        $emptyList = new ScheduleVisitList(50, 'Home visits', new DateTimeImmutable('2026-03-10 09:00'), new DateTimeImmutable('2026-03-10 12:00'), []);
        $dataset = new ScheduleDataset($monday, $tuesday, [
            new ScheduleProviderDay($monday, 7, 'Pat Provider', [self::appointment(1, '2026-03-09 08:00')]),
            new ScheduleProviderDay($monday, 8, 'Sam Provider', []),
            new ScheduleProviderDay($tuesday, 7, 'Pat Provider', [$emptyList]),
            new ScheduleProviderDay($tuesday, 8, 'Sam Provider', [self::appointment(2, '2026-03-10 08:00')]),
        ]);

        $busy = $dataset->withoutEmptyDays();

        self::assertSame($monday, $busy->from);
        self::assertSame($tuesday, $busy->to);
        self::assertSame([[7, '2026-03-09'], [8, '2026-03-10']], array_map(
            static fn(ScheduleProviderDay $day): array => [$day->providerId, $day->date->format('Y-m-d')],
            $busy->providerDays
        ));
        self::assertSame(2, $busy->appointmentCount());
        self::assertCount(4, $dataset->providerDays);
    }

    public function testAnAppointmentAndItsPatient(): void
    {
        $details = new SchedulePatientDetails(
            new DateTimeImmutable('1950-06-01'),
            75,
            '1 Main St',
            'Apt 2',
            'Springfield',
            'IL',
            '62701',
            '555-0100',
            '555-0101',
            '',
            '123-45-6789',
            'Medicare',
            'MA001',
        );
        $appointment = new ScheduleAppointment(
            5,
            new DateTimeImmutable('2026-03-09 13:30'),
            null,
            'Office Visit',
            new ScheduleStatus('@', 'Arrived', '#FFDDDD'),
            'Bring meds',
            new SchedulePatient(10, 'P10', 'Doe', 'Jane', 'Q', $details),
            new ScheduleNextAppointment(new DateTimeImmutable('2026-04-01 09:05'), 'Pat Provider'),
        );

        self::assertSame(
            [
                'eventId' => 5,
                'date' => '2026-03-09',
                'time' => '13:30',
                'timeLabel' => '1:30 PM',
                'order' => null,
                'category' => 'Office Visit',
                'status' => ['code' => '@', 'title' => 'Arrived', 'color' => '#FFDDDD'],
                'comment' => 'Bring meds',
                'patient' => [
                    'pid' => 10,
                    'pubpid' => 'P10',
                    'name' => 'Doe, Jane Q',
                    'lastName' => 'Doe',
                    'firstName' => 'Jane',
                    'middleName' => 'Q',
                    'details' => [
                        'dob' => '1950-06-01',
                        'age' => 75,
                        'street' => '1 Main St',
                        'streetLine2' => 'Apt 2',
                        'city' => 'Springfield',
                        'state' => 'IL',
                        'postalCode' => '62701',
                        'phoneHome' => '555-0100',
                        'phoneCell' => '555-0101',
                        'phoneWork' => '',
                        'ssn' => '123-45-6789',
                        'insuranceName' => 'Medicare',
                        'insuranceId' => 'MA001',
                    ],
                ],
                'nextAppointment' => ['date' => '2026-04-01', 'time' => '09:05', 'timeLabel' => '9:05 AM', 'provider' => 'Pat Provider'],
            ],
            $appointment->toArray(true)
        );
    }

    public function testPatientDetailsAreNullWhenNotRead(): void
    {
        self::assertNull(self::appointment(1, '2026-03-09 08:00')->toArray(false)['patient']['details']);
    }

    public function testAVisitListAndItsPatientsCount(): void
    {
        $visitList = new ScheduleVisitList(
            50,
            'Home visits',
            new DateTimeImmutable('2026-03-09 09:00'),
            new DateTimeImmutable('2026-03-09 12:00'),
            [self::appointment(1, '2026-03-09 09:00', 1), self::appointment(2, '2026-03-09 09:00', 2)]
        );
        $day = new ScheduleProviderDay(new DateTimeImmutable('2026-03-09'), 7, 'Pat Provider', [self::appointment(3, '2026-03-09 08:00'), $visitList]);

        $data = $day->toArray(false);

        self::assertSame(3, $data['appointmentCount']);
        self::assertSame(['appointment', 'visitList'], array_column($data['items'], 'type'));
        $item = $data['items'][1];
        self::assertArrayHasKey('visitList', $item);
        self::assertSame('Home visits', $item['visitList']['title']);
        self::assertSame('09:00', $item['visitList']['startLabel']);
        self::assertSame('12:00', $item['visitList']['endLabel']);
        self::assertSame([1, 2], array_column($item['visitList']['appointments'], 'order'));
    }

    /**
     * @param array{string, string, string, string} $parts last, first, middle, expected
     */
    #[DataProvider('nameProvider')]
    public function testName(array $parts): void
    {
        [$last, $first, $middle, $expected] = $parts;
        self::assertSame($expected, (new SchedulePatient(1, '', $last, $first, $middle, null))->name());
    }

    /**
     * @return array<string, array{array{string, string, string, string}}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nameProvider(): array
    {
        return [
            'all parts' => [['Doe', 'Jane', 'Q', 'Doe, Jane Q']],
            'no middle' => [['Doe', 'Jane', '', 'Doe, Jane']],
            'last only' => [['Doe', '', '', 'Doe']],
            'first only' => [['', 'Jane', '', 'Jane']],
        ];
    }

    public function testIdsMustBePositive(): void
    {
        $this->expectException(DomainException::class);
        new SchedulePatient(0, '', 'Doe', 'Jane', '', null);
    }
}
