<?php

/**
 * What the catalog records about a class, interface, or trait: where it is, what it extends, and its public surface
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

final readonly class ClassInfo
{
    /**
     * @param array<string, string> $constants  name => string value, or the source text of a non-string value
     * @param list<EventMethod>     $methods    public methods
     * @param list<string>          $properties public properties, as `Type $name`
     * @param list<string>          $interfaces interfaces it implements (for an interface, the ones it extends)
     * @param list<string>          $traits     traits it uses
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
        public array $interfaces = [],
        public array $traits = [],
    ) {
    }

    /**
     * A copy with a different constant table.
     *
     * @param array<string, string> $constants name => string value, or the source text of a non-string value
     */
    public function withConstants(array $constants): self
    {
        return new self(
            $this->fqcn,
            $this->site,
            $this->parent,
            $this->abstract,
            $this->final,
            $this->summary,
            $constants,
            $this->methods,
            $this->properties,
            $this->interfaces,
            $this->traits,
        );
    }
}
