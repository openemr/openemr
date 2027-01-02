<?php

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\FacilityService;
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

final class FacilityServiceTest extends TestCase
{
    private FacilityService $facilityService;

    private FacilityFixtureManager $fixtureManager;

    private array $facilityFixture;

    /** @var list<string> */
    private array $createdFacilityUuids = [];

    protected function setUp(): void
    {
        $this->facilityService = new FacilityService();
        $this->fixtureManager = new FacilityFixtureManager();
        $this->facilityFixture = (array) $this->fixtureManager->getSingleFacilityFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFacilityUuids as $uuid) {
            UuidRegistryCleanup::deleteRowAndUuidEntry('facility', $uuid);
        }
        $this->fixtureManager->removeFixtures();
    }

    #[Test]
    public function testInsertFailure(): void
    {
        $this->facilityFixture["name"] = "A";
        $this->facilityFixture["facility_npi"] = "12345";
        unset($this->facilityFixture["name"]);

        $actualResult = $this->facilityService->insert($this->facilityFixture);

        $this->assertFalse($actualResult->isValid());

        $this->assertArrayHasKey("name", $actualResult->getValidationMessages());
        $this->assertArrayHasKey("facility_npi", $actualResult->getValidationMessages());
        $this->assertEquals(2, count($actualResult->getValidationMessages()));
    }

    #[Test]
    public function testInsertSuccess(): void
    {
        $actualResult = $this->facilityService->insert($this->facilityFixture);
        $insertedData = $actualResult->getData();
        $insertedFacility = is_array($insertedData) ? ($insertedData[0] ?? null) : null;
        if (is_array($insertedFacility)) {
            $this->trackFacilityUuid($insertedFacility);
        }
        $this->assertTrue($actualResult->isValid());
        $this->assertEquals(1, count($actualResult->getData()));

        $dataResult = $actualResult->getData()[0];
        $this->assertIsArray($dataResult);
        $this->assertArrayHasKey("id", $dataResult);
        $this->assertGreaterThan(0, $dataResult["id"]);
        $this->assertArrayHasKey("uuid", $dataResult);

        $this->assertEquals(0, count($actualResult->getValidationMessages()));
        $this->assertTrue($actualResult->isValid());
        $this->assertEquals(0, count($actualResult->getInternalErrors()));
        $this->assertFalse($actualResult->hasInternalErrors());
    }

    #[Test]
    public function testUpdateFailure(): void
    {
        $insertResult = $this->facilityService->insert($this->facilityFixture);
        $insertedData = $insertResult->getData();
        $insertedFacility = is_array($insertedData) ? ($insertedData[0] ?? null) : null;
        if (is_array($insertedFacility)) {
            $this->trackFacilityUuid($insertedFacility);
        }

        $this->facilityFixture["name"] = "A";

        $actualResult = $this->facilityService->update("not-a-uuid", $this->facilityFixture);

        $this->assertFalse($actualResult->isValid());

        $this->assertArrayHasKey("name", $actualResult->getValidationMessages());
        $this->assertArrayHasKey("uuid", $actualResult->getValidationMessages());
        $this->assertEquals(2, count($actualResult->getValidationMessages()));
    }

    #[Test]
    public function testUpdateSuccess(): void
    {
        $actualResult = $this->facilityService->insert($this->facilityFixture);
        $insertedData = $actualResult->getData();
        $insertedFacility = is_array($insertedData) ? ($insertedData[0] ?? null) : null;
        if (is_array($insertedFacility)) {
            $this->trackFacilityUuid($insertedFacility);
        }
        $this->assertTrue($actualResult->isValid());
        $this->assertEquals(1, count($actualResult->getData()));

        $dataResult = $actualResult->getData()[0];
        $this->assertIsArray($dataResult);
        $this->assertArrayHasKey("id", $dataResult);
        $this->assertGreaterThan(0, $dataResult["id"]);
        $this->assertArrayHasKey("uuid", $dataResult);

        $actualUuid = $dataResult["uuid"];

        $this->facilityFixture["email"] = "help@pennfirm.com";
        $this->facilityService->update($actualUuid, $this->facilityFixture);

        $sql = "SELECT `uuid`, `email` FROM `facility` WHERE `uuid` = ?";
        $result = sqlQuery($sql, [UuidRegistry::uuidToBytes($actualUuid)]);
        $this->assertEquals($actualUuid, UuidRegistry::uuidToString($result["uuid"]));
        $this->assertEquals("help@pennfirm.com", $result["email"]);
    }

    #[Test]
    public function testFacilityQueries(): void
    {
        $this->fixtureManager->installFacilityFixtures();

        $result = sqlQuery("SELECT `uuid` FROM `facility`");
        $existingUuid = UuidRegistry::uuidToString($result['uuid']);
        // getOne
        $actualResult = $this->facilityService->getOne($existingUuid);
        $resultData = $actualResult->getData()[0];
        $this->assertNotNull($resultData);
        $this->assertEquals($existingUuid, $resultData["uuid"]);
        $this->assertArrayHasKey("name", $resultData);
        $this->assertArrayHasKey("uuid", $resultData);

        // getOne - validate uuid
        $expectedUuid = $resultData["uuid"];
        $actualResult = $this->facilityService->getOne($expectedUuid);
        $resultData = $actualResult->getData()[0];
        $this->assertNotNull($resultData);
        $this->assertEquals($expectedUuid, $resultData["uuid"]);

        // getOne - with an invalid uuid
        $actualResult = $this->facilityService->getOne("not-a-uuid");
        $this->assertEquals(1, count($actualResult->getValidationMessages()));
        $this->assertEquals(0, count($actualResult->getInternalErrors()));
        $this->assertEquals(0, count($actualResult->getData()));

        // getAll
        $actualResult = $this->facilityService->getAll(["facility_npi" => "0123456789"]);
        $this->assertNotNull($actualResult);
        $this->assertEquals(2, count($actualResult->getData()));

        foreach ($actualResult->getData() as $facilityRecord) {
            $this->assertArrayHasKey("name", $resultData);
            $this->assertArrayHasKey("uuid", $resultData);
            $this->assertEquals("0123456789", $facilityRecord["facility_npi"]);
        }
    }

    public function testGetFacilityForUser(): void
    {
        $this->fixtureManager->installFacilityFixtures();

        $actualResult = $this->facilityService->getFacilityForUser(1);
        $this->assertNotNull($actualResult);
    }

    /**
     * @param array<mixed> $facilityData
     */
    private function trackFacilityUuid(array $facilityData): void
    {
        $uuid = $facilityData['uuid'] ?? null;
        if (is_string($uuid)) {
            $this->createdFacilityUuids[] = $uuid;
        }
    }
}
