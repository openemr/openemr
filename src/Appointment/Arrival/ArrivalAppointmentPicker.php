<?php

/**
 * ArrivalAppointmentPicker
 *
 * Chooses which of a patient's appointments today a payment checks in (calendar_arrived() in
 * library/encounter_events.inc.php, called from the front payment screen). With one
 * appointment, it is that one, as before. With several:
 * - canceled, no-show and checked-out appointments are left out;
 * - if the patient has already arrived for one, that one: the payment is for the visit the
 *   patient is at;
 * - otherwise the one whose start time is nearest now (the earlier one on a tie).
 * When none is left, there is nothing to check in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Arrival;

use DateTimeImmutable;

final readonly class ArrivalAppointmentPicker
{
    public function __construct(
        private ArrivalStatuses $statuses,
    ) {
    }

    /**
     * The key of the chosen appointment, or null when none can be checked in.
     *
     * @param array<array-key, mixed> $appointments today's appointment rows (fetchAppointments()),
     *        each with pc_startTime (HH:MM:SS) and pc_apptstatus
     * @param DateTimeImmutable $now the instant the appointments were fetched for, so the day of
     *        the rows and the time they are ranked against agree
     */
    public function pick(array $appointments, DateTimeImmutable $now): int|string|null
    {
        if (count($appointments) === 1) {
            return array_key_first($appointments);
        }

        $nowSeconds = (int) $now->format('G') * 3600 + (int) $now->format('i') * 60 + (int) $now->format('s');

        $open = [];
        foreach ($appointments as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = is_string($row['pc_apptstatus'] ?? null) ? $row['pc_apptstatus'] : '';
            if ($this->statuses->isOver($status)) {
                continue;
            }
            $open[] = [
                'key' => $key,
                'start' => self::seconds($row['pc_startTime'] ?? null),
                'arrived' => $this->statuses->isArrived($status),
            ];
        }

        $arrived = array_values(array_filter($open, static fn(array $item): bool => $item['arrived']));
        $pool = $arrived !== [] ? $arrived : $open;
        if ($pool === []) {
            return null;
        }

        // Nearest now; on a tie the earlier; an unreadable time last. usort keeps the order of
        // equal items, so the first of the list wins after that.
        usort($pool, static function (array $a, array $b) use ($nowSeconds): int {
            if ($a['start'] === null || $b['start'] === null) {
                return ($a['start'] === null) <=> ($b['start'] === null);
            }
            return [abs($a['start'] - $nowSeconds), $a['start']] <=> [abs($b['start'] - $nowSeconds), $b['start']];
        });
        return $pool[0]['key'];
    }

    /** Seconds after midnight of an HH:MM or HH:MM:SS time, or null. */
    private static function seconds(mixed $time): ?int
    {
        if (!is_string($time) || preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $time, $match) !== 1) {
            return null;
        }
        return (int) $match[1] * 3600 + (int) $match[2] * 60 + (int) ($match[3] ?? 0);
    }
}
