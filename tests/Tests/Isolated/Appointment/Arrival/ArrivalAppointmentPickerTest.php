<?php

/**
 * Isolated ArrivalAppointmentPicker Test
 *
 * Which of a patient's appointments today a payment checks in: the only one; else, leaving out
 * canceled, no-show and checked-out ones, the one the patient has arrived for, or the one
 * nearest now.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Arrival;

use DateTimeImmutable;
use OpenEMR\Appointment\Arrival\ArrivalAppointmentPicker;
use OpenEMR\Appointment\Arrival\ArrivalStatuses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArrivalAppointmentPickerTest extends TestCase
{
    /**
     * @param list<array{string, string}> $appointments start time and status of each
     */
    #[DataProvider('choices')]
    public function testPicksTheAppointmentToCheckIn(string $now, array $appointments, ?int $expected): void
    {
        $picker = new ArrivalAppointmentPicker(new ArrivalStatuses(['@', '~'], ['>', '!']));
        $rows = array_map(
            static fn(array $appointment): array => ['pc_startTime' => $appointment[0], 'pc_apptstatus' => $appointment[1]],
            $appointments,
        );

        $this->assertSame($expected, $picker->pick($rows, new DateTimeImmutable('2026-11-29 ' . $now)));
    }

    /**
     * @return array<string, array{string, list<array{string, string}>, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function choices(): array
    {
        return [
            'the only appointment, whatever its status' => ['09:00', [['14:00:00', 'x']], 0],
            'the nearest now, later in the day' => ['13:40', [['09:00:00', '-'], ['14:00:00', '-']], 1],
            'the nearest now, earlier in the day' => ['10:00', [['09:00:00', '-'], ['14:00:00', '-']], 0],
            'the earlier on a tie' => ['11:30', [['14:00:00', '-'], ['09:00:00', '-']], 1],
            'seconds count: just past the middle, the later' => ['11:30:30', [['09:00:00', '-'], ['14:00:00', '-']], 1],
            'seconds of the start time count' => ['11:30', [['09:00:00', '-'], ['14:00:30', '-']], 0],
            'the one the patient has arrived for' => ['13:55', [['09:00:00', '~'], ['14:00:00', '-']], 0],
            'canceled, no show and canceled late are left out' => ['09:00', [['09:00:00', 'x'], ['09:15:00', '?'], ['09:30:00', '%'], ['16:00:00', '-']], 3],
            'checked out is left out' => ['09:30', [['09:00:00', '>'], ['14:00:00', '-']], 1],
            'left without a visit is left out' => ['09:30', [['09:00:00', '!'], ['14:00:00', '*']], 1],
            'nothing left to check in' => ['09:30', [['09:00:00', '>'], ['14:00:00', 'x']], null],
            'an unreadable time comes last' => ['09:00', [['', '-'], ['16:00:00', '-']], 1],
        ];
    }

    public function testKeepsTheKeysOfTheRows(): void
    {
        $picker = new ArrivalAppointmentPicker(new ArrivalStatuses([], []));
        $now = new DateTimeImmutable('2026-11-29 15:00');

        $this->assertSame(7, $picker->pick([
            3 => ['pc_startTime' => '09:00:00', 'pc_apptstatus' => '-'],
            7 => ['pc_startTime' => '15:15:00', 'pc_apptstatus' => '-'],
        ], $now));
        $this->assertNull($picker->pick([], $now));
    }
}
