<?php

/**
 * The confirmations a user may pick: the Appointment Confirmation list's options in use, in
 * the list's order, by code, each with its title in the user's language.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Confirmation;

use OpenEMR\Common\Database\QueryUtils;

final class ConfirmationChoices
{
    /**
     * @return array<string, string> titles by code
     */
    public static function active(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `option_id`, `title` FROM `list_options` WHERE `list_id` = ? AND `activity` = 1'
            . ' ORDER BY `seq`, `title`',
            [ConfirmationLabel::LIST_ID]
        );
        $choices = [];
        foreach ($rows as $row) {
            $code = $row['option_id'] ?? null;
            $title = $row['title'] ?? null;
            if (is_string($code) && $code !== '') {
                $choices[$code] = is_string($title) ? xl_list_label($title) : '';
            }
        }
        return $choices;
    }

    /**
     * The choices as the appointment dialog lists them: not contacted (''), then each code with
     * its name; a code the appointment has that is no longer in use stays, so a save keeps it.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function forDialog(string $current): array
    {
        $choices = [['value' => '', 'label' => xl('Not contacted')]];
        $active = self::active();
        foreach ($active as $code => $title) {
            $choices[] = ['value' => $code, 'label' => ConfirmationLabel::of($code, $title)];
        }
        if ($current !== '' && !array_key_exists($current, $active)) {
            $choices[] = ['value' => $current, 'label' => $current];
        }
        return $choices;
    }
}
