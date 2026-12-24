<?php

/**
 * Second work phone returned when an Eye Exam provider changes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class ProviderPhone
{
    /**
     * @param array<mixed>|false $provider
     */
    public static function alternate(array|false $provider): string
    {
        if ($provider === false) {
            return '';
        }

        $phone = $provider['phonew2'] ?? null;
        return is_string($phone) ? $phone : '';
    }
}
