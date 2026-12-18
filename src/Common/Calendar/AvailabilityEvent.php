<?php

/**
 * Input event row as returned by fetchEvents().
 * Only the fields used by the availability engine are required.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Calendar;

/**
 * Input event row as returned by fetchEvents().
 * Only the fields used by the availability engine are required.
 */
final readonly class AvailabilityEvent
{
    /**
     * @param int    $catid       Event category (2=in-office, 3=out-of-office, else reserved)
     * @param string $eventDate   Date in 'Y-m-d' format
     * @param string $startTime   Time in 'H:i:s' format
     * @param int    $duration    Duration in seconds
     * @param int    $prefcatid   Preferred category ID (0 if none)
     */
    public function __construct(
        public int $catid,
        public string $eventDate,
        public string $startTime,
        public int $duration,
        public int $prefcatid
    ) {}

    /**
     * Create from a fetchEvents() result row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromFetchEventsRow(array $row): self
    {
        /** @var int|string|null $catidRaw */
        $catidRaw = $row['pc_catid'] ?? 0;
        /** @var int|string|null $eventDateRaw */
        $eventDateRaw = $row['pc_eventDate'] ?? '';
        /** @var int|string|null $startTimeRaw */
        $startTimeRaw = $row['pc_startTime'] ?? '';
        /** @var int|string|null $durationRaw */
        $durationRaw = $row['pc_duration'] ?? 0;
        /** @var int|string|null $prefcatidRaw */
        $prefcatidRaw = $row['pc_prefcatid'] ?? 0;

        return new self(
            (int) $catidRaw,
            (string) $eventDateRaw,
            (string) $startTimeRaw,
            (int) $durationRaw,
            (int) $prefcatidRaw
        );
    }
}
