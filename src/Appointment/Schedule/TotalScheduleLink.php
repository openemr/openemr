<?php

/**
 * What the calendar's Total Schedule button opens: the dates and providers the calendar is
 * showing. A day view gives its day, a week view its week, and a month view its month (not the
 * days of the months before and after that fill its first and last weeks).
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

final class TotalScheduleLink
{
    /**
     * The window's query for a calendar view, or null when the view has no range to show.
     *
     * @param string $viewtype day, week or month
     * @param string $startingDate the view's first date, m/d/Y as the calendar keeps it
     * @param string $endingDate   the view's last date, m/d/Y
     * @param list<array<mixed>> $providerRows the calendar's provider rows, each with an id
     * @return array{from: string, to: string, providers: list<int>}|null
     */
    public static function forCalendarView(string $viewtype, string $startingDate, string $endingDate, array $providerRows): ?array
    {
        if (!in_array($viewtype, ['day', 'week', 'month'], true)) {
            return null;
        }
        $from = self::date($startingDate);
        $to = self::date($endingDate);
        if ($from === null || $to === null || $to < $from) {
            return null;
        }
        if ($viewtype === 'month') {
            // The month grid is padded with days of the months around it (up to six at each
            // end, depending on the week's first day), so either end can be in another month.
            // Its middle day is always in the month shown.
            $middle = $from->modify('+' . intdiv((int) $from->diff($to)->days, 2) . ' days');
            $from = $middle->modify('first day of this month');
            $to = $middle->modify('last day of this month');
        }
        $providers = [];
        foreach ($providerRows as $row) {
            $id = $row['id'] ?? null;
            $id = is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : 0);
            if ($id > 0) {
                $providers[$id] = $id;
            }
        }
        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'providers' => array_values($providers),
        ];
    }

    private static function date(string $mdy): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!n/j/Y', $mdy);
        return $date === false ? null : $date;
    }
}
