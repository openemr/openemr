<?php

/**
 * Who covers a user's tasks while they are away: their tasks and queues show in the covering
 * user's inbox from the first day away through the last.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskCoverage
{
    /** The longest absence one coverage spans. */
    public const MAX_DAYS = 366;

    /**
     * @param int    $userId        users.id of who is away
     * @param int    $coveredBy     users.id of who covers
     * @param string $userName      the away user's name
     * @param string $coveredByName the covering user's name
     * @throws \DomainException for someone covering themselves, or days out of order or too far apart
     */
    public function __construct(
        public int $userId,
        public int $coveredBy,
        public \DateTimeImmutable $startsOn,
        public \DateTimeImmutable $endsOn,
        public string $userName = '',
        public string $coveredByName = '',
    ) {
        if ($userId === $coveredBy) {
            throw new \DomainException('No one covers for themselves');
        }
        if ($endsOn < $startsOn) {
            throw new \DomainException('The last day away comes after the first');
        }
        if ($startsOn->diff($endsOn)->days > self::MAX_DAYS) {
            throw new \DomainException('A coverage spans at most a year');
        }
    }

    /** Whether the coverage is on during this day. */
    public function isOnDuring(\DateTimeImmutable $day): bool
    {
        $date = $day->format('Y-m-d');
        return $date >= $this->startsOn->format('Y-m-d') && $date <= $this->endsOn->format('Y-m-d');
    }
}
