<?php

/**
 * Capturing stub for asserting the arguments the mutator passes to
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
 * Capturing stub for asserting the arguments the mutator passes to
 * ChangelogGenerator::generate(). Returns a minimal body so the
 * prepend logic can still execute; assertions inspect the captured
 * fields on the returned object.
 */
final class CapturingChangelogGenerator extends ChangelogGenerator
{
    public string $base = '';
    public string $head = '';
    public ?string $title = null;
    public ?string $compareLinkOverride = null;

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
        $this->base = $base;
        $this->head = $head;
        $this->title = $title;
        $this->compareLinkOverride = $compareLinkOverride;
        return "## [{$title}](placeholder) - 2026-07-12\n\n### Fixed\n\n  - captured ([#1](https://x/1))\n\n";
    }
}
