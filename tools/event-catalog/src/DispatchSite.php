<?php

/**
 * A call to an event dispatcher's dispatch() method
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

final readonly class DispatchSite
{
    /**
     * @param ?string       $eventClass the class of the dispatched object, when it can be worked out
     * @param ?EventNameRef $name       null when dispatch() is called with no name, so Symfony uses the class name
     * @param string        $callee     the expression dispatch() is called on, as source text
     * @param bool          $exactClass true when `new` shows the object is exactly $eventClass; false when
     *                                  $eventClass is only a declared type, which a subclass can satisfy
     */
    public function __construct(
        public CodeSite $site,
        public ?string $eventClass,
        public ?EventNameRef $name,
        public string $callee,
        public bool $exactClass = false,
    ) {
    }
}
