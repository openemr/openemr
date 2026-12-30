<?php

/**
 * Stub resolver that returns a fixed previous-release version string,
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Release;

use OpenEMR\Release\BranchVersionResolver;

/**
 * Stub resolver that returns a fixed previous-release version string,
 * bypassing the manifest fetch that BranchVersionResolver would make in
 * production. Tests inject this so they don't need a network round-trip
 * to openemr/website-openemr/data/releases.json.
 */
final readonly class StubBranchVersionResolver extends BranchVersionResolver
{
    public function __construct(private string $previousVersion)
    {
        // repoDir doesn't matter -- previousRelease() is overridden and
        // never reaches the parent's git-tag fallback path.
        parent::__construct('/tmp');
    }

    public function previousRelease(string $targetVersion): string
    {
        return $this->previousVersion;
    }
}
