<?php

/**
 * PrescriptionService reports the form a prescription is dispensed in, falling
 * back to the drug's form when the prescription records none.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\PrescriptionService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrescriptionServiceDrugFormTest extends TestCase
{
    private const DRUG_NAME = 'PrescriptionServiceDrugFormTest drug';
    // drug_form options from sql/database.sql: 2 is tablet, 3 is capsule.
    private const TABLET = '2';

    private FixtureManager $fixtureManager;
    private string $pubpid;
    private string $patientUuid;
    private int $drugId;

    protected function setUp(): void
    {
        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $fixture = $this->fixtureManager->getPatientFixtures()[0];
        $this->assertIsArray($fixture);
        $this->assertIsString($fixture['pubpid']);
        $this->pubpid = $fixture['pubpid'];
        $patient = QueryUtils::querySingleRow('SELECT uuid FROM patient_data WHERE pubpid = ?', [$this->pubpid]);
        $this->assertIsArray($patient);
        $this->assertIsString($patient['uuid']);
        $this->patientUuid = UuidRegistry::uuidToString($patient['uuid']);
        $this->drugId = QueryUtils::sqlInsert(
            'INSERT INTO drugs (name, form) VALUES (?, ?)',
            [self::DRUG_NAME, self::TABLET]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE drug_id = ?', [$this->drugId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM drugs WHERE drug_id = ?', [$this->drugId]);
        $this->fixtureManager->removePatientFixtures();
    }

    /**
     * @return array<string, array{?int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            // The prescription form saves the blank option, 0, when no form is picked.
            'blank form option' => [0, 'tablet'],
            'no form' => [null, 'tablet'],
            'own form' => [3, 'capsule'],
        ];
    }

    #[Test]
    #[DataProvider('formProvider')]
    public function reportsTheDrugFormWhenThePrescriptionHasNone(?int $form, string $expectedTitle): void
    {
        $insert = <<<'SQL'
            INSERT INTO prescriptions (
                patient_id,
                drug_id,
                drug,
                form,
                quantity,
                txDate,
                usage_category_title,
                request_intent_title
            )
            SELECT
                pid,
                ?,
                ?,
                ?,
                '30',
                CURDATE(),
                'Home/Community',
                'Order'
            FROM patient_data
            WHERE pubpid = ?
            SQL;
        QueryUtils::sqlStatementThrowException($insert, [$this->drugId, self::DRUG_NAME, $form, $this->pubpid]);

        $result = (new PrescriptionService())->getAll(['patient.uuid' => $this->patientUuid]);

        $this->assertSame([], $result->getValidationMessages());
        $data = $result->getData();
        $this->assertIsArray($data);
        $rows = array_values(array_filter(
            $data,
            static fn(mixed $row): bool => is_array($row) && ($row['drug'] ?? null) === self::DRUG_NAME
        ));
        $this->assertCount(1, $rows);
        $this->assertSame($expectedTitle, $rows[0]['drug_form_title'] ?? null);
    }
}
