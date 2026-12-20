<?php

/**
 * Which daily schedule was asked for: a provider (provider=ID) and a date (date=Y-m-d).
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
use OpenEMR\Common\Http\InputString;
use Symfony\Component\HttpFoundation\InputBag;

final readonly class ScheduleQuery
{
    private function __construct(
        public int $providerId,
        public DateTimeImmutable $date,
    ) {
    }

    /**
     * The provider and date from a request's query, or null when either is missing or isn't
     * a positive ID or a real Y-m-d date. A value sent as an array (`date[]=...`) is refused
     * here rather than left to InputBag::getString(), which would throw.
     *
     * @param InputBag<string> $query
     */
    public static function fromQuery(InputBag $query): ?self
    {
        $provider = InputString::of($query, 'provider');
        $dateText = InputString::of($query, 'date');
        if ($provider === null || $dateText === null) {
            return null;
        }
        if (!ctype_digit($provider) || (int) $provider <= 0) {
            return null;
        }
        // createFromFormat() throws a ValueError on a NUL byte instead of returning false.
        if (str_contains($dateText, "\0")) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);
        if ($date === false || $date->format('Y-m-d') !== $dateText) {
            return null;
        }
        return new self((int) $provider, $date);
    }
}
