<?php

/**
 * A public method of an event class
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

final readonly class EventMethod
{
    /**
     * @param string $signature `name(Type $param = default): Return`
     * @param string $summary   first paragraph of the docblock, or ''
     */
    public function __construct(
        public string $name,
        public string $signature,
        public string $summary,
        public bool $static,
    ) {
    }
}
