<?php

namespace OpenEMR\Tests\RestControllers\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganization;
use OpenEMR\RestControllers\FHIR\FhirOrganizationRestController;
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use OpenEMR\Tests\RestControllers\FHIR\Trait\FhirResponseAssertionTrait;
use OpenEMR\Tests\RestControllers\FHIR\Trait\JsonResponseHandlerTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class FhirOrganizationRestControllerTest extends TestCase
{
    use JsonResponseHandlerTrait;
    use FhirResponseAssertionTrait;

    private FhirOrganizationRestController $fhirOrganizationController;

    /*
     * FacilityFixtureManager
     */
    private FacilityFixtureManager $fixtureManager;

    private array $fhirFixture;

    /** @var list<string> */
    private array $createdFacilityUuids = [];

    protected function setUp(): void
    {
        $this->fhirOrganizationController = new FhirOrganizationRestController();
        // disable regular error logging
        $this->fhirOrganizationController->setLogger($this->createMock(LoggerInterface::class));
        $this->fixtureManager = new FacilityFixtureManager();

        $this->fhirFixture = (array) $this->fixtureManager->getSingleFhirFacilityFixture();
        unset($this->fhirFixture['id']);
        unset($this->fhirFixture['meta']);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFacilityUuids as $uuid) {
            UuidRegistryCleanup::deleteRowAndUuidEntry('facility', $uuid);
        }
        $this->fixtureManager->removeFixtures();
    }

    public function testPost(): void
    {
        $actualResult = $this->postOrganization();
        $this->assertEquals(Response::HTTP_CREATED, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertArrayHasKey('uuid', $contents);
        $this->assertNotEmpty($contents['uuid']);
    }

    public function testInvalidPost(): void
    {
        unset($this->fhirFixture['name']);

        $actualResult = $this->postOrganization();
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertGreaterThan(0, count($contents['validationErrors']));
    }

    public function testPatch(): void
    {
        $actualResult = $this->postOrganization();
        $contents = $this->getJsonContents($actualResult);
        $fhirId = $contents['uuid'];

        $this->fhirFixture['name'] = 'test-fixture-Glenmark Clinic';
        $actualResult = $this->fhirOrganizationController->patch($fhirId, $this->fhirFixture);
        $this->assertEquals(Response::HTTP_OK, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertEquals($fhirId, $contents['id']);
    }

    public function testInvalidPatch(): void
    {
        $this->postOrganization();

        $this->fhirFixture['name'] = 'Smithers Clinic';
        $actualResult = $this->fhirOrganizationController->patch('bad-uuid', $this->fhirFixture);

        $this->assertEquals(Response::HTTP_BAD_REQUEST, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertGreaterThan(0, count($contents['validationErrors']));
    }

    public function testGetOne(): void
    {
        $actualResult = $this->postOrganization();
        $contents = $this->getJsonContents($actualResult);
        $fhirId = $contents['uuid'];

        $actualResult = $this->fhirOrganizationController->getOne($fhirId);
        $this->assertEquals(Response::HTTP_OK, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertNotEmpty($contents, "getOne() should have returned a result");
        $this->assertEquals($fhirId, $contents['id']);
    }

    public function testGetOneNoMatch(): void
    {
        $this->postOrganization();

        $actualResult = $this->fhirOrganizationController->getOne("not-a-matching-uuid");
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $actualResult->getStatusCode());
        $contents = $this->getJsonContents($actualResult);
        $this->assertEquals(1, count($contents['validationErrors']));
    }

    public function testGetAll(): void
    {
        $this->postOrganization();

        $searchParams = ['address-state' => 'MA'];
        $actualResults = $this->fhirOrganizationController->getAll($searchParams);
        $fhirOrganization = new FHIROrganization();
        $this->assertFhirBundleResponse($actualResults, Response::HTTP_OK, $fhirOrganization->get_fhirElementName());
    }

    private function postOrganization(): Response
    {
        $response = $this->fhirOrganizationController->post($this->fhirFixture);
        $contents = $this->getJsonContents($response);
        if (is_string($contents['uuid'] ?? null)) {
            $this->createdFacilityUuids[] = $contents['uuid'];
        }
        return $response;
    }
}
