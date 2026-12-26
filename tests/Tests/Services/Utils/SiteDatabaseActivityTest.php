<?php

/**
 * Runs the upgrade page's statement lookup against the database server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Utils;

use OpenEMR\Services\Utils\SiteDatabaseActivity;
use PHPUnit\Framework\TestCase;

final class SiteDatabaseActivityTest extends TestCase
{
    public function testTheLookupLeavesItselfOut(): void
    {
        $lookups = array_filter(
            SiteDatabaseActivity::runningStatements(),
            static fn (string $statement): bool => str_contains($statement, 'PROCESSLIST'),
        );

        $this->assertSame([], $lookups);
    }
}
