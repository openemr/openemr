<?php

/**
 * The event-name argument of a dispatch or listener call, as written in the source
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

final readonly class EventNameRef
{
    /**
     * @param string  $expression the argument as source text
     * @param ?string $className  set when the argument is a class constant, `Foo::BAR`
     * @param ?string $constant   the constant name, set with $className
     * @param ?string $literal    the string value, set when the argument is a string literal
     */
    public function __construct(
        public string $expression,
        public ?string $className = null,
        public ?string $constant = null,
        public ?string $literal = null,
    ) {
    }

    /**
     * `Fqcn::CONSTANT` for a class-constant reference, otherwise null.
     */
    public function constantKey(): ?string
    {
        if ($this->className === null || $this->constant === null) {
            return null;
        }
        return $this->className . '::' . $this->constant;
    }
}
