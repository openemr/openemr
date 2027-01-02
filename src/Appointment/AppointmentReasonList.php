<?php

/**
 * AppointmentReasonList
 *
 * The Appointment Reasons list (appt_reasons) as the appointment's Reason field uses it. Its
 * options are grouped by the Appointment Reason Groups list (appt_reason_groups), whose option
 * id is in each reason's subtype.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use OpenEMR\Common\Database\QueryUtils;

final readonly class AppointmentReasonList
{
    /**
     * The reasons the field's menu offers: the list's active options, by group and then in the
     * list's order. A reason without a group, or whose group was removed or turned off, comes
     * last under Other. Staff may also type their own.
     *
     * @return list<array{title: string, code: string, group: string}> code is the bare number
     *         the menu shows, '' for none
     */
    public static function choices(): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                r.title,
                r.codes,
                g.title AS group_title
            FROM list_options AS r
            LEFT JOIN list_options AS g
                ON
                    g.list_id = 'appt_reason_groups'
                    AND g.option_id = r.subtype
                    AND g.activity = 1
            WHERE r.list_id = 'appt_reasons' AND r.activity = 1
            ORDER BY g.option_id IS NULL, g.seq, g.title, r.seq, r.title
            SQL
        );
        $choices = [];
        foreach ($rows as $row) {
            $title = self::title($row['title'] ?? null);
            if ($title === null) {
                continue;
            }
            $code = self::code($row['codes'] ?? null);
            $separator = strpos($code, ':');
            $group = $row['group_title'] ?? null;
            $choices[] = [
                'title' => $title,
                'code' => $separator === false ? $code : substr($code, $separator + 1),
                'group' => is_string($group) && $group !== '' ? xl_list_label($group) : xl('Other'),
            ];
        }
        return $choices;
    }

    /**
     * Each reason's code by its lowercase title. Options turned off count too, so a reason picked
     * before keeps its code; where two have one title, the active one's.
     *
     * @return array<array-key, string>
     */
    public static function codes(): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT title, codes FROM list_options WHERE list_id = 'appt_reasons' ORDER BY activity DESC, seq, title"
        );
        $codes = [];
        foreach ($rows as $row) {
            $title = self::title($row['title'] ?? null);
            if ($title !== null) {
                $codes[mb_strtolower($title)] ??= self::code($row['codes'] ?? null);
            }
        }
        return $codes;
    }

    /**
     * An option's title as a reason, or null when it can't be one: semicolons separate reasons,
     * and one that is blank or too long would only be refused once picked.
     */
    private static function title(mixed $title): ?string
    {
        if (!is_string($title) || str_contains($title, ';')) {
            return null;
        }
        $reason = AppointmentReason::normalize($title);
        return $reason === '' || mb_strlen($reason) > AppointmentReason::MAX_LENGTH ? null : $reason;
    }

    /**
     * The one code an option's reason is saved with: its SNOMED CT code, else its first.
     */
    private static function code(mixed $codes): string
    {
        $codes = array_values(array_filter(
            array_map(trim(...), explode(';', is_string($codes) ? $codes : '')),
            static fn(string $code): bool => $code !== ''
        ));
        foreach ($codes as $code) {
            if (str_starts_with($code, 'SNOMED-CT:')) {
                return $code;
            }
        }
        return $codes[0] ?? '';
    }
}
