<?php

/**
 * Whether the eye exam has dim-light pupil sizes to show.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class DimPupils
{
    /**
     * True when any saved size has a value, so the dim pupils panel opens
     * showing it.
     *
     * @param mixed ...$sizes the DIMODPUPILSIZE1/2 and DIMOSPUPILSIZE1/2 values
     */
    public static function anyMeasured(mixed ...$sizes): bool
    {
        return array_any($sizes, static fn (mixed $size): bool => is_string($size) && $size !== '');
    }
}
