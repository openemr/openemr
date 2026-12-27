<?php

/**
 * Turns a requested measure into text that is safe to use in an export file name
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cqm\QrdaControllers;

use Composer\Pcre\Preg;

final class MeasureFileName
{
    private const GENERIC_LABEL = 'measures';

    /**
     * Returns the measure id, or null unless it has only letters, digits, `_`, `-` and `.`, with no leading `.`.
     *
     * This rule also protects saved reports. The QRDA I export puts the id in a `glob()` pattern and deletes every
     * file that matches, so never allow a path separator or a wildcard (`*`, `?`, `[`, `]`, `{`, `}`) here.
     *
     * @param mixed $measure a measure id, or a measure row with a `measure_id` key
     */
    public static function fromMeasure(mixed $measure): ?string
    {
        $id = is_array($measure) ? ($measure['measure_id'] ?? null) : $measure;
        if (!is_string($id) || !Preg::isMatch('/\A[A-Za-z0-9_-][A-Za-z0-9._-]*\z/', $id)) {
            return null;
        }

        return $id;
    }

    /**
     * Names the zip after its measure when it holds exactly one, and generically otherwise.
     *
     * @param mixed $measures the requested measures
     */
    public static function zipLabel(mixed $measures): string
    {
        if (!is_array($measures) || count($measures) !== 1) {
            return self::GENERIC_LABEL;
        }

        return self::fromMeasure(array_values($measures)[0]) ?? self::GENERIC_LABEL;
    }
}
