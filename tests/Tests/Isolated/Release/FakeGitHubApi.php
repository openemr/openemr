<?php

/**
 * Test-only override of GitHubApi that returns injected data instead of
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Release;

use OpenEMR\Release\GitHubApi;

/**
 * Test-only override of GitHubApi that returns injected data instead of
 * shelling out to `gh`. Kept alongside the tests since it has no other
 * consumers.
 */
final class FakeGitHubApi extends GitHubApi
{
    /**
     * @param list<string> $shas
     * @param list<array{number: int, title: string, labels: list<array{name: string}>, url: string, author: string}> $prs
     * @param list<array<string, mixed>> $advisories
     */
    public function __construct(
        private readonly array $shas,
        private readonly array $prs,
        private readonly array $advisories,
    ) {
        parent::__construct('openemr/openemr');
    }

    /**
     * @return list<string>
     */
    public function commitsBetweenRefs(string $base, string $head): array
    {
        return $this->shas;
    }

    /**
     * @param list<string> $shas
     * @return list<array{number: int, title: string, labels: list<array{name: string}>, url: string, author: string}>
     */
    public function prsForCommits(array $shas): array
    {
        return $this->prs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function publishedAdvisories(): array
    {
        return $this->advisories;
    }
}
