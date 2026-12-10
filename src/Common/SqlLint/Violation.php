<?php

/**
 * A sqruff finding in one SQL nowdoc, positioned in the nowdoc's body
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

final readonly class Violation
{
    /**
     * @param ?string $code the sqruff rule code; sqruff reports parse errors without one
     */
    public function __construct(
        public int $line,
        public int $column,
        public ?string $code,
        public string $message,
    ) {
    }

    public function isParseError(): bool
    {
        return $this->code === null;
    }
}
