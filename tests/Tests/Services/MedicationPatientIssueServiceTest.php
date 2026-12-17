<?php

/**
 * Exercise medication issue lookup against a connection-local table.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\MedicationPatientIssueService;
use PHPUnit\Framework\TestCase;

final class MedicationPatientIssueServiceTest extends TestCase
{
    public function testLookupAcceptsIntegerAndStringIssueIds(): void
    {
        QueryUtils::sqlStatementThrowException('CREATE TEMPORARY TABLE lists_medication (id BIGINT PRIMARY KEY AUTO_INCREMENT, list_id BIGINT, drug_dosage_instructions TEXT)');
        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO lists_medication (list_id, drug_dosage_instructions) VALUES (?, ?)',
                [42, 'Example instructions']
            );

            $service = new MedicationPatientIssueService();
            $record = $service->getRecordByIssueListId('42');
            self::assertNotNull($record);
            self::assertSame('Example instructions', $record['drug_dosage_instructions']);
            self::assertSame($record, $service->getRecordByIssueListId(42));
            self::assertNull($service->getRecordByIssueListId(43));
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE lists_medication');
        }
    }
}
