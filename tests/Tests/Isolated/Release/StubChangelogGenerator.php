<?php

/**
 * Non-capturing stub: returns a fixed section body regardless of
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Release;

use OpenEMR\Release\ChangelogGenerator;
use OpenEMR\Release\GitHubApi;

/**
 * Non-capturing stub: returns a fixed section body regardless of
 * arguments, sufficient for prepend/replace/idempotence assertions.
 */
final class StubChangelogGenerator extends ChangelogGenerator
{
    public function __construct()
    {
        parent::__construct(new GitHubApi('test/test'));
    }

    public function generate(
        string $base,
        string $head,
        ?string $title = null,
        bool $includeGhsa = true,
        ?string $compareLinkOverride = null,
    ): string {
        $version = $title ?? 'unknown';
        $link = $compareLinkOverride ?? $head;
        return sprintf(
            "## [%s](https://github.com/openemr/openemr/compare/%s...%s) - 2026-07-12\n\n### Fixed\n\n  - stub body ([#42](https://github.com/openemr/openemr/pull/42))\n\n",
            $version,
            $base,
            $link,
        );
    }
}
