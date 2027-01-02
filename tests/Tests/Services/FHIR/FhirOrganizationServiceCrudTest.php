<?php

namespace OpenEMR\Tests\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganization;
use OpenEMR\Services\FHIR\FhirOrganizationService;
use OpenEMR\Services\FHIR\Serialization\FhirOrganizationSerializer;
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

final class FhirOrganizationServiceCrudTest extends TestCase
{
    private FacilityFixtureManager $fixtureManager;

    private FHIROrganization $fhirOrganizationFixture;
    private FhirOrganizationService $fhirOrganizationService;

    /** @var list<string> */
    private array $createdFacilityUuids = [];

    protected function setUp(): void
    {
        $this->fixtureManager = new FacilityFixtureManager();
        $fixture = (array) $this->fixtureManager->getSingleFhirFacilityFixture();
        $this->fhirOrganizationFixture = FhirOrganizationSerializer::deserialize($fixture);
        $this->fhirOrganizationService = new FhirOrganizationService();
        $this->fhirOrganizationService->setLogger($this->createMock(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFacilityUuids as $uuid) {
            UuidRegistryCleanup::deleteRowAndUuidEntry('facility', $uuid);
        }
        $this->fixtureManager->removeFixtures();
    }

    #[Test]
    public function testInsert(): void
    {
        $this->fhirOrganizationFixture->setId(null);
        $processingResult = $this->fhirOrganizationService->insert($this->fhirOrganizationFixture);
        $processingData = $processingResult->getData();
        $insertedFacility = is_array($processingData) ? ($processingData[0] ?? null) : null;
        if (is_array($insertedFacility) && is_string($insertedFacility['uuid'] ?? null)) {
            $this->createdFacilityUuids[] = $insertedFacility['uuid'];
        }
        $this->assertTrue($processingResult->isValid());

        $dataResult = $processingResult->getData()[0];
        $this->assertGreaterThan(0, $dataResult['id']);
        $this->assertArrayHasKey('uuid', $dataResult);
        $this->assertIsString($dataResult['uuid']);
    }

    #[Test]
    public function testInsertWithErrors(): void
    {
        $this->fhirOrganizationFixture->setName(null);
        $processingResult = $this->fhirOrganizationService->insert($this->fhirOrganizationFixture);
        $processingData = $processingResult->getData();
        $insertedFacility = is_array($processingData) ? ($processingData[0] ?? null) : null;
        if (is_array($insertedFacility) && is_string($insertedFacility['uuid'] ?? null)) {
            $this->createdFacilityUuids[] = $insertedFacility['uuid'];
        }
        $this->assertFalse($processingResult->isValid());
        $this->assertEquals(0, count($processingResult->getData()));
    }

    #[Test]
    public function testUpdate(): void
    {
        $this->fhirOrganizationFixture->setId(null);
        $processingResult = $this->fhirOrganizationService->insert($this->fhirOrganizationFixture);
        $processingData = $processingResult->getData();
        $insertedFacility = is_array($processingData) ? ($processingData[0] ?? null) : null;
        if (is_array($insertedFacility) && is_string($insertedFacility['uuid'] ?? null)) {
            $this->createdFacilityUuids[] = $insertedFacility['uuid'];
        }
        $this->assertTrue($processingResult->isValid());

        $dataResult = $processingResult->getData()[0];
        $fhirId = $dataResult['uuid'];
        $this->assertIsString($fhirId);

        $this->fhirOrganizationFixture->setName('test-fixture-Glenmark Clinic');
        $this->fhirOrganizationFixture->setId($fhirId);
        $actualResult = $this->fhirOrganizationService->update($fhirId, $this->fhirOrganizationFixture);
        $this->assertTrue($actualResult->isValid());

        $actualFhirRecord = $actualResult->getData()[0];
        $actualName = $actualFhirRecord->getName();
        $this->assertEquals('test-fixture-Glenmark Clinic', $actualName);

        $this->assertEquals($fhirId, $actualFhirRecord->getId());
    }

    #[Test]
    public function testUpdateWithErrors(): void
    {
        $actualResult = $this->fhirOrganizationService->update('bad-uuid', $this->fhirOrganizationFixture);
        $this->assertFalse($actualResult->isValid());
        $this->assertGreaterThan(0, count($actualResult->getValidationMessages()));
        $this->assertEquals(0, count($actualResult->getInternalErrors()));
        $this->assertEquals(0, count($actualResult->getData()));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function addressSearchProvider(): array
    {
        return [
            'address' => ['address', 'no-such-street'],
            'address-postalcode' => ['address-postalcode', '00000'],
        ];
    }

    #[Test]
    #[DataProvider('addressSearchProvider')]
    public function testAddressSearchDoesNotError(string $param, string $value): void
    {
        // facility and insurance company rows have different address columns
        $result = $this->fhirOrganizationService->getAll([$param => $value]);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getInternalErrors());
    }
}
