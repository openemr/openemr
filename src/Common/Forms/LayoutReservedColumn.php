<?php

/**
 * Whether a layout field id is a column the product still names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

/**
 * MySQL matches the column either way, so the reserved list does too.
 */
final class LayoutReservedColumn
{
    /**
     * @param list<string> $names
     */
    public static function listed(string $fieldId, array $names): bool
    {
        foreach ($names as $name) {
            if (strcasecmp($fieldId, $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
