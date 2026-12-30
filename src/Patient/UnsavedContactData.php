<?php

/**
 * The parts of a patient's contact data that a demographics save can fail to store
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient;

enum UnsavedContactData
{
    case Addresses;
    case Telecoms;
    case RelatedPersons;

    /**
     * Tell the user what to check, one line for each part. Empty when everything was saved.
     */
    public static function notice(self ...$unsaved): string
    {
        $messages = array_map(static fn(self $part): string => $part->message(), $unsaved);
        return implode(PHP_EOL, array_unique($messages));
    }

    private function message(): string
    {
        return match ($this) {
            self::Addresses => xl("Not all of the patient's additional addresses were saved. Please check them."),
            self::Telecoms => xl("Not all of the patient's additional phone numbers and email addresses were saved. Please check them."),
            self::RelatedPersons => xl("Not all of the patient's related persons were saved. Please check them."),
        };
    }
}
