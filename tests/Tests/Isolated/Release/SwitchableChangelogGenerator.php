<?php

/**
 * Mutable stub whose body can be swapped between calls -- lets tests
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
 * Mutable stub whose body can be swapped between calls -- lets tests
 * simulate the post-GHSA-publish amendment flow (release-time body ->
 * post-ghsa body -> back again) without spinning up the full
 * generator machinery.
 */
final class SwitchableChangelogGenerator extends ChangelogGenerator
{
    public string $body = '';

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
        return $this->body;
    }
}
