<?php

/**
 * Parses the stored value of a multiple-provider list field
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms\Types;

final class ProviderIdList
{
    /**
     * Split a pipe-separated list of provider ids into canonical id strings.
     *
     * Stored values, such as a layout default typed by an administrator, may
     * pad an id with spaces or leading zeros ("1| 02"). Strip both so each id
     * compares equal, as a string, to the provider's users.id.
     *
     * @return list<string>
     */
    public static function fromStoredValue(string $storedValue): array
    {
        return array_map(
            static fn(string $id): string => ltrim(trim($id), '0'),
            explode('|', $storedValue)
        );
    }
}
