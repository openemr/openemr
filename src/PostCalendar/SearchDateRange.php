<?php

/**
 * Turns the calendar search form's dates into event query arguments.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PostCalendar;

final class SearchDateRange
{
    /**
     * Arguments for postcalendar_userapi_pcGetEvents(), which uses its own
     * default range unless it gets both dates. A blank date therefore leaves
     * both out.
     *
     * @return array{}|array{start: string, end: string}
     */
    public static function eventArgs(mixed $start, mixed $end): array
    {
        if (!is_string($start) || $start === '' || !is_string($end) || $end === '') {
            return [];
        }
        return ['start' => $start, 'end' => $end];
    }
}
