<?php

/**
 * What a schedule window's template receives: the appointments of some providers over a range
 * of dates, by day and then by provider. toArray() gives it as plain arrays with a version
 * number, so the template never sees an object, and the same data can later be offered to
 * practice-written templates.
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

/**
 * @phpstan-import-type ProviderDayData from ScheduleProviderDay
 * @phpstan-type ScheduleData array{
 *     version: int,
 *     from: string,
 *     to: string,
 *     appointmentCount: int,
 *     days: list<array{date: string, providers: list<ProviderDayData>}>
 * }
 */
final readonly class ScheduleDataset
{
    /** Raised whenever a key is removed or changes meaning; adding a key keeps it. */
    public const VERSION = 1;

    /**
     * @param list<ScheduleProviderDay> $providerDays by date, then in the order the providers were asked for
     */
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public array $providerDays,
    ) {
    }

    public function appointmentCount(): int
    {
        $count = 0;
        foreach ($this->providerDays as $providerDay) {
            $count += $providerDay->appointmentCount();
        }
        return $count;
    }

    /**
     * The same schedule without the provider days that have no patient appointments (a Visit
     * List with no patients on it counts as none), for a window that lists only busy days.
     */
    public function withoutEmptyDays(): self
    {
        return new self(
            $this->from,
            $this->to,
            array_values(array_filter(
                $this->providerDays,
                static fn(ScheduleProviderDay $providerDay): bool => $providerDay->appointmentCount() > 0
            )),
        );
    }

    /**
     * @return ScheduleData
     */
    public function toArray(bool $twelveHourTime): array
    {
        $days = [];
        foreach ($this->providerDays as $providerDay) {
            $date = $providerDay->date->format('Y-m-d');
            $days[$date] ??= ['date' => $date, 'providers' => []];
            $days[$date]['providers'][] = $providerDay->toArray($twelveHourTime);
        }
        return [
            'version' => self::VERSION,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'appointmentCount' => $this->appointmentCount(),
            'days' => array_values($days),
        ];
    }
}
