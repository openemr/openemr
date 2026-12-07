<?php

/**
 * One nowdoc tagged SQL, located in its PHP source
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

final readonly class SqlNowdoc
{
    /**
     * @param string $sql the body with the closing marker's indentation removed, as PHP evaluates it
     * @param int $firstLine the source line of the body's first line
     * @param string $indentation the closing marker's indentation, which PHP strips from every body line
     * @param int $bodyStart byte offset of the body's first character in the source
     * @param int $bodyLength byte length of the body in the source, without the newline before the closing marker
     */
    public function __construct(
        public string $sql,
        public int $firstLine,
        public string $indentation,
        public int $bodyStart,
        public int $bodyLength,
    ) {
    }
}
