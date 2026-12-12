<?php

/**
 * What the catalog records about a class: where it is, what it extends, and its public surface
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

final readonly class ClassInfo
{
    /**
     * @param array<string, string> $constants  name => string value, or the source text of a non-string value
     * @param list<EventMethod>     $methods    public methods
     * @param list<string>          $properties public properties, as `Type $name`
     */
    public function __construct(
        public string $fqcn,
        public CodeSite $site,
        public ?string $parent,
        public bool $abstract,
        public bool $final,
        public string $summary,
        public array $constants,
        public array $methods,
        public array $properties,
    ) {
    }
}
