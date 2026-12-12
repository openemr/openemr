<?php

/**
 * A place in the source: file, line, and the enclosing method or function
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

final readonly class CodeSite
{
    /**
     * @param string $file  path relative to the project root
     * @param string $scope `Class::method`, `function()`, or `(file scope)`
     */
    public function __construct(
        public string $file,
        public int $line,
        public string $scope,
    ) {
    }
}
