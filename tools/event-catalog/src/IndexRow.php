<?php

/**
 * One event-name constant as the catalog indexes it
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

final readonly class IndexRow
{
    /**
     * @param string             $value    the event name the constant holds
     * @param string             $fqcn     the class that declares the constant
     * @param string             $constant the constant's name
     * @param list<DispatchSite> $sites    every site that dispatches it, core and module
     * @param DispatchStatus     $status   where it is dispatched
     * @param string             $label    the text for the Dispatched column
     */
    public function __construct(
        public string $value,
        public string $fqcn,
        public string $constant,
        public array $sites,
        public DispatchStatus $status,
        public string $label,
    ) {
    }
}
