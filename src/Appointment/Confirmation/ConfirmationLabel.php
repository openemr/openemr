<?php

/**
 * How an appointment confirmation reads: the list's short code and its full name together
 * (L/M – Left message). The Appointment Confirmation list (apptconfirm) keeps the code as the
 * option's ID, which pc_confirmation stores, and the full name as its title.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Confirmation;

final class ConfirmationLabel
{
    /** The list_options list of confirmations. */
    public const LIST_ID = 'apptconfirm';

    /**
     * @param string $code  the option's ID, as stored
     * @param string $title its title, translated; '' when the option is gone from the list
     */
    public static function of(string $code, string $title): string
    {
        if ($title === '' || $title === $code) {
            return $code;
        }
        return $code === '' ? $title : $code . ' – ' . $title;
    }
}
