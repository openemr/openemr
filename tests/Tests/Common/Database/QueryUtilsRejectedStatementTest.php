<?php

/**
 * Retry loops recognize a duplicate key by SqlQueryException::$sqlError, so a
 * real duplicate must be reported there and not in the message.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\TestCase;

final class QueryUtilsRejectedStatementTest extends TestCase
{
    public function testADuplicateKeyIsReportedInSqlErrorOnly(): void
    {
        $caught = null;
        try {
            // Copies a row onto its own primary key, so nothing is ever written.
            QueryUtils::sqlInsert('INSERT INTO `globals` SELECT * FROM `globals` LIMIT 1');
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertStringContainsString('Duplicate entry', $caught->sqlError);
        $this->assertStringNotContainsString('Duplicate entry', $caught->getMessage());
        $this->assertStringNotContainsString('globals', $caught->getMessage());
        // 1062 is MySQL's number for a duplicate key.
        $this->assertStringContainsString('SQL error number: 1062.', $caught->getPrevious()?->getMessage() ?? '');
    }
}
