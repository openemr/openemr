<?php

/**
 * One provider's appointments on one date, in the order the day runs: timed appointments by
 * start time and each Visit List at its block's start, after the timed appointments that start
 * then.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateTimeImmutable;
use DomainException;

/**
 * @phpstan-import-type AppointmentData from ScheduleAppointment
 * @phpstan-import-type VisitListData from ScheduleVisitList
 * @phpstan-type ProviderDayData array{
 *     id: int,
 *     name: string,
 *     appointmentCount: int,
 *     items: list<array{type: 'appointment', appointment: AppointmentData}|array{type: 'visitList', visitList: VisitListData}>
 * }
 */
final readonly class ScheduleProviderDay
{
    /**
     * @param list<ScheduleAppointment|ScheduleVisitList> $items in the order the day runs
     */
    public function __construct(
        public DateTimeImmutable $date,
        public int $providerId,
        public string $providerName,
        public array $items,
    ) {
        if ($providerId <= 0) {
            throw new DomainException('Schedule provider ID must be positive');
        }
    }

    /**
     * How many patient appointments the day has, counting each Visit List's patients.
     */
    public function appointmentCount(): int
    {
        $count = 0;
        foreach ($this->items as $item) {
            $count += $item instanceof ScheduleVisitList ? count($item->appointments) : 1;
        }
        return $count;
    }

    /**
     * @return ProviderDayData
     */
    public function toArray(bool $twelveHourTime): array
    {
        $items = [];
        foreach ($this->items as $item) {
            $items[] = $item instanceof ScheduleVisitList
                ? ['type' => 'visitList', 'visitList' => $item->toArray($twelveHourTime)]
                : ['type' => 'appointment', 'appointment' => $item->toArray($twelveHourTime)];
        }
        return [
            'id' => $this->providerId,
            'name' => $this->providerName,
            'appointmentCount' => $this->appointmentCount(),
            'items' => $items,
        ];
    }
}
