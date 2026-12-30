<?php

/**
 * Tests for FhirSpecimenService construction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\FHIR\FhirSpecimenService;
use PHPUnit\Framework\TestCase;

final class FhirSpecimenServiceTest extends TestCase
{
    private const SPECIMEN_IDENTIFIER = 'fhir-specimen-service-test';

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM procedure_specimen WHERE specimen_identifier = ?',
            [self::SPECIMEN_IDENTIFIER],
        );
    }

    public function testConstructionBackfillsMissingSpecimenUuids(): void
    {
        $specimenId = QueryUtils::sqlInsert(
            'INSERT INTO procedure_specimen (procedure_order_id, procedure_order_seq, specimen_identifier) VALUES (?, ?, ?)',
            [0, 1, self::SPECIMEN_IDENTIFIER],
        );

        new FhirSpecimenService();

        $uuid = QueryUtils::fetchSingleValue(
            'SELECT uuid FROM procedure_specimen WHERE procedure_specimen_id = ?',
            'uuid',
            [$specimenId],
        );
        $this->assertIsString($uuid);
        $this->assertSame(16, strlen($uuid));
    }

    /**
     * A status no stored specimen can have is a valid search that finds nothing, not a validation error.
     */
    public function testSearchByStatusNoSpecimenHasIsValidAndEmpty(): void
    {
        $result = (new FhirSpecimenService())->getAll(['status' => 'unavailable']);

        $this->assertSame([], $result->getValidationMessages());
        $this->assertSame([], $result->getData());
    }
}
