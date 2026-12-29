<?php

/**
 * One copyright line in a file header that is not in the standard form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\LicenseHeaders;

final readonly class CopyrightLine
{
    /**
     * @param int $line 1-based line in the file
     * @param non-empty-string $current the line's text as written, without comment decoration
     * @param string $standard the same notice as `@copyright Copyright (c) ...`
     * @param int $offset byte offset of `$current` in the file
     */
    public function __construct(
        public int $line,
        public string $current,
        public string $standard,
        public int $offset,
    ) {
    }
}
