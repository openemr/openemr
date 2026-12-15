<?php

/**
 * A column added to the live table is accepted by the layout quoter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Database;

use OpenEMR\Common\Database\LayoutColumnUpdate;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LayoutColumnScratchTest extends TestCase
{
    private const COLUMN = 'zz_lbf_scratch';

    protected function tearDown(): void
    {
        $this->dropColumn();
    }

    /**
     * Adding a patient column and clearing the schema cache lets the quoter accept it.
     */
    #[Test]
    public function testAScratchColumnIsAccepted(): void
    {
        $this->dropColumn();
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            ALTER TABLE patient_data ADD COLUMN zz_lbf_scratch varchar(32) DEFAULT NULL
            SQL
        );
        QueryUtils::clearSchemaCache();

        $sql = LayoutColumnUpdate::patientStatement(self::COLUMN);

        $this->assertSame(
            'UPDATE patient_data SET `zz_lbf_scratch` = ? WHERE pid = ?',
            $sql
        );
    }

    private function dropColumn(): void
    {
        QueryUtils::clearSchemaCache();
        $fields = QueryUtils::listTableFields('patient_data');
        if (!in_array(self::COLUMN, $fields, true)) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            ALTER TABLE patient_data DROP COLUMN zz_lbf_scratch
            SQL
        );
        QueryUtils::clearSchemaCache();
    }
}
