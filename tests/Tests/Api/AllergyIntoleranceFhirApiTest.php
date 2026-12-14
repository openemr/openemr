<?php

/**
 * FHIR AllergyIntolerance API tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Subramani Nagaraj <yuvamani.mani@gmail.com>
 * @copyright Copyright (c) 2026 Subramani Nagaraj <yuvamani.mani@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests for the FHIR AllergyIntolerance read endpoints:
 *   GET /fhir/AllergyIntolerance           (search  -> returns a Bundle)
 *   GET /fhir/AllergyIntolerance/:uuid     (read one -> returns a single AllergyIntolerance)
 *
 * Modeled on ConditionFhirApiTest / EncounterFhirApiTest. POST/PUT coverage lives in
 * AllergyIntoleranceFhirWriteApiTest; this file seeds via POST only so GET can read
 * a real resource, then cleans up the lists rows in tearDown.
 *
 * These tests PIN CURRENT SERVER BEHAVIOR, not the FHIR spec:
 * - Search bundles use type "collection" (FhirResourcesService), not "searchset".
 * - getOne on a well-formed but nonexistent uuid returns 404 with an empty JSON
 *   array; a malformed uuid returns 400 with validationErrors -- not an
 *   OperationOutcome (RestControllerHelper::handleFhirProcessingResult).
 */
final class AllergyIntoleranceFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/AllergyIntolerance';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;

    /** @var array<string, mixed> */
    private array $fhirFixture;

    /** FHIR uuid of the patient that owns the seeded allergy. */
    private string $patientUuid;

    protected function setUp(): void
    {
        $baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->testClient = new ApiTestClient($baseUrl, false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $patients = $this->fixtureManager->getPatientFixtures();
        $firstPatient = $patients[0];
        $this->assertIsArray($firstPatient);
        $patientRecord = QueryUtils::querySingleRow(
            'SELECT uuid FROM patient_data WHERE pubpid = ?',
            [$firstPatient['pubpid']]
        );
        $this->assertIsArray($patientRecord);
        $this->patientUuid = UuidRegistry::uuidToString($patientRecord['uuid']);

        $fixtureData = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/allergy-intolerance.json'),
            true
        );
        $this->assertIsArray($fixtureData);
        $fixture = $fixtureData[0];
        $this->assertIsArray($fixture);
        $fixture['patient'] = ['reference' => 'Patient/' . $this->patientUuid];
        unset($fixture['id']);
        $stringKeyedFixture = [];
        foreach ($fixture as $key => $value) {
            $this->assertIsString($key);
            $stringKeyedFixture[$key] = $value;
        }
        $this->fhirFixture = $stringKeyedFixture;
    }

    protected function tearDown(): void
    {
        // uuid_registry rows must come down first — the helper's
        // subselect reads the lists uuid, so deleting the lists row
        // first would orphan the registry entry.
        UuidRegistryCleanup::sweepRowsAndUuidEntries(
            'lists',
            "type = 'allergy' AND title LIKE 'test-fixture%'"
        );
        UuidRegistryCleanup::sweepRowsAndUuidEntries(
            'lists',
            "type = 'allergy' AND comments LIKE 'test-fixture%'"
        );
        if (isset($this->fixtureManager)) {
            $this->fixtureManager->removePatientFixtures();
        }
        try {
            $this->testClient->cleanupRevokeAuth();
        } finally {
            $this->testClient->cleanupClient();
        }
    }

    // ---------------------------------------------------------------------
    // Happy path: search
    // ---------------------------------------------------------------------

    /**
     * Searching by a patient with no allergies should return an empty Bundle
     * with HTTP 200 -- NOT a 404. This is the coverage the original
     * AllergyIntoleranceFhirApiTest already had.
     */
    public function testSearchByPatientReturnsEmptyWhenNoAllergy(): void
    {
        $result = $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid]);
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $bundle = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($bundle);
        $this->assertEquals('Bundle', $bundle['resourceType'] ?? null);
        $this->assertEquals('collection', $bundle['type'] ?? null);
        $this->assertSame(0, $bundle['total'] ?? null);
        $this->assertEmpty($bundle['entry'] ?? []);
    }

    /**
     * Searching by patient should return a FHIR Bundle (type "collection")
     * that includes the seeded allergy.
     */
    public function testSearchByPatientReturnsSeededAllergy(): void
    {
        $uuid = $this->createAllergy();

        $result = $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid]);
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $body = $result->getBody()->getContents();
        $this->assertNotEmpty($body, 'AllergyIntolerance search should return a body');
        $bundle = json_decode((string) $body, true);
        $this->assertIsArray($bundle);
        $this->assertEquals('Bundle', $bundle['resourceType'] ?? null);
        $this->assertEquals('collection', $bundle['type'] ?? null);
        $this->assertArrayHasKey('entry', $bundle);
        $this->assertIsArray($bundle['entry']);
        $this->assertNotEmpty($bundle['entry'], 'Search should return at least the seeded allergy');

        $found = false;
        foreach ($bundle['entry'] as $entry) {
            $this->assertIsArray($entry);
            $this->assertArrayHasKey('resource', $entry);
            $this->assertIsArray($entry['resource']);
            $this->assertEquals('AllergyIntolerance', $entry['resource']['resourceType'] ?? null);
            if (($entry['resource']['id'] ?? null) === $uuid) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'Search by patient should include the seeded allergy');
    }

    /**
     * Searching by the seeded allergy's _id should return exactly that one
     * AllergyIntolerance, and it should reference the seeded patient.
     */
    public function testSearchByIdReturnsSeededAllergy(): void
    {
        $uuid = $this->createAllergy();

        $result = $this->testClient->get(self::ENDPOINT, ['_id' => $uuid]);
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $bundle = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($bundle);
        $this->assertArrayHasKey('entry', $bundle);
        $this->assertIsArray($bundle['entry']);
        $this->assertCount(1, $bundle['entry'], 'Search by _id should return a single allergy');

        $this->assertIsArray($bundle['entry'][0]);
        $this->assertArrayHasKey('resource', $bundle['entry'][0]);
        $resource = $bundle['entry'][0]['resource'];
        $this->assertIsArray($resource);
        $this->assertEquals($uuid, $resource['id']);
        $this->assertCanonicalPatient($resource);
    }

    /**
     * A search that matches no allergy should return an empty Bundle with
     * HTTP 200 -- NOT a 404.
     */
    public function testSearchNoMatchReturnsEmptyBundle(): void
    {
        $result = $this->testClient->get(
            self::ENDPOINT,
            ['_id' => '00000000-0000-0000-0000-000000000000']
        );
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $bundle = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($bundle);
        $this->assertEquals('Bundle', $bundle['resourceType'] ?? null);
        $this->assertEquals('collection', $bundle['type'] ?? null);
        $this->assertSame(0, $bundle['total'] ?? null, 'No-match search should have total 0');
        $this->assertEmpty($bundle['entry'] ?? [], 'No-match search should have no entries');
    }

    // ---------------------------------------------------------------------
    // Happy path: read one
    // ---------------------------------------------------------------------

    /**
     * Reading the seeded allergy by uuid should return exactly that
     * AllergyIntolerance, and it should reference the seeded patient.
     */
    public function testReadByUuidReturnsSeededAllergy(): void
    {
        $uuid = $this->createAllergy();

        $result = $this->testClient->get(self::ENDPOINT . '/' . $uuid);
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $resource = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($resource);
        $this->assertEquals('AllergyIntolerance', $resource['resourceType'] ?? null);
        $this->assertEquals($uuid, $resource['id'] ?? null);
        $this->assertCanonicalPatient($resource);

        $notes = $resource['note'] ?? null;
        $this->assertIsArray($notes);
        $this->assertIsArray($notes[0] ?? null);
        $this->assertSame(
            'test-fixture allergy intolerance for penicillin',
            $notes[0]['text'] ?? null,
            'AllergyIntolerance.note should survive the write/read round trip'
        );

        $reactions = $resource['reaction'] ?? null;
        $this->assertIsArray($reactions);
        $this->assertIsArray($reactions[0] ?? null);
        $manifestations = $reactions[0]['manifestation'] ?? null;
        $this->assertIsArray($manifestations);
        $this->assertIsArray($manifestations[0] ?? null);
        $codings = $manifestations[0]['coding'] ?? null;
        $this->assertIsArray($codings);
        $this->assertIsArray($codings[0] ?? null);
        $this->assertSame('247472004', $codings[0]['code'] ?? null);
        $this->assertSame('http://snomed.info/sct', $codings[0]['system'] ?? null);
    }

    // ---------------------------------------------------------------------
    // Error paths: read one
    // ---------------------------------------------------------------------

    /**
     * A well-formed but nonexistent uuid should return 404 with an empty JSON
     * array, not a 200, not {}, and not an OperationOutcome.
     */
    public function testReadNonexistentUuidReturnsNotFound(): void
    {
        $result = $this->testClient->get(
            self::ENDPOINT . '/' . $this->fixtureManager->getUnregisteredUuid()
        );
        $this->assertEquals(Response::HTTP_NOT_FOUND, $result->getStatusCode());

        $raw = trim((string) $result->getBody()->getContents());
        $this->assertNotSame('', $raw, '404 should return a JSON body');
        $this->assertSame(
            '[',
            $raw[0],
            '404 body must be a JSON array [], not an object {} or an OperationOutcome'
        );
        $body = json_decode($raw, true);
        $this->assertIsArray($body);
        $this->assertSame([], $body);
    }

    /**
     * A malformed uuid should return 400 with validationErrors, not an
     * OperationOutcome.
     */
    public function testReadMalformedUuidIsBadRequest(): void
    {
        $result = $this->testClient->get(self::ENDPOINT . '/not-a-valid-uuid');
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $result->getStatusCode());

        $body = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('validationErrors', $body);
    }

    /**
     * Searching by patient A must not return an allergy owned by patient B.
     *
     * The other search tests above only install one patient, so a server
     * that silently ignored `?patient=` would still match — the seeded
     * allergy would be the only row either way. This test seeds an
     * allergy for patient A AND an allergy for a different patient B,
     * then asserts patient A's `?patient=` search returns A's allergy
     * but not B's.
     */
    public function testSearchByPatientExcludesOtherPatientsAllergy(): void
    {
        $uuidA = $this->createAllergy();

        $patientBUuid = $this->resolveSecondPatientUuid();
        $uuidB = $this->createAllergyForPatient($patientBUuid);
        $this->assertNotSame($uuidA, $uuidB, 'The two seeded allergies must have distinct uuids');

        $result = $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid]);
        $this->assertEquals(Response::HTTP_OK, $result->getStatusCode());

        $bundle = json_decode((string) $result->getBody()->getContents(), true);
        $this->assertIsArray($bundle);
        $this->assertArrayHasKey('entry', $bundle);
        $this->assertIsArray($bundle['entry']);

        $ids = $this->collectResourceIds($bundle['entry']);
        $this->assertContains(
            $uuidA,
            $ids,
            'Patient A ?patient= search must include patient A allergy'
        );
        $this->assertNotContains(
            $uuidB,
            $ids,
            'Patient A ?patient= search must NOT include patient B allergy'
        );
    }

    // ---------------------------------------------------------------------
    // Authorization
    // ---------------------------------------------------------------------

    /**
     * Search without a valid token should be rejected with 401 and an OAuth denial body.
     */
    public function testSearchUnauthorizedReturns401(): void
    {
        $unauthClient = new ApiTestClient(
            getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost',
            false
        );
        $result = $unauthClient->get(self::ENDPOINT);
        $this->assertOAuthUnauthorizedResponse($result);
    }

    /**
     * Read-one without a valid token should be rejected with 401 and an OAuth denial body.
     */
    public function testReadUnauthorizedReturns401(): void
    {
        $uuid = $this->createAllergy();
        $unauthClient = new ApiTestClient(
            getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost',
            false
        );
        $result = $unauthClient->get(self::ENDPOINT . '/' . $uuid);
        $this->assertOAuthUnauthorizedResponse($result);
    }

    private function createAllergy(): string
    {
        return $this->createAllergyForPatient($this->patientUuid);
    }

    /**
     * POST a fixture AllergyIntolerance bound to the given patient and
     * return its uuid. Used by the cross-patient-exclusion test to seed
     * an allergy for a second patient; delegates to the same fhirFixture
     * shape with the patient reference swapped.
     */
    private function createAllergyForPatient(string $patientUuid): string
    {
        $fixture = $this->fhirFixture;
        $fixture['patient'] = ['reference' => 'Patient/' . $patientUuid];
        $result = $this->testClient->post(self::ENDPOINT, $fixture);
        $body = (string) $result->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $result->getStatusCode(),
            'Seeding AllergyIntolerance should return 201. Body: ' . $body
        );
        $row = json_decode($body, true);
        $this->assertIsArray($row);
        $this->assertIsString($row['uuid'] ?? null, 'Seeding AllergyIntolerance should return its uuid');
        return $row['uuid'];
    }

    /**
     * Resolve a second fixture patient's FHIR uuid. installPatientFixtures()
     * in setUp registers every patient listed in patients.php; the second
     * entry gives us a distinct patient to seed an allergy against for
     * the cross-patient-exclusion test.
     */
    private function resolveSecondPatientUuid(): string
    {
        $patients = $this->fixtureManager->getPatientFixtures();
        $this->assertGreaterThan(
            1,
            count($patients),
            'patients.php must seed at least two patients for the cross-patient test'
        );
        $secondPatient = $patients[1];
        $this->assertIsArray($secondPatient);
        $pubpid = $secondPatient['pubpid'] ?? null;
        $this->assertIsString($pubpid, 'Second patient fixture must carry a pubpid');

        $record = QueryUtils::querySingleRow(
            'SELECT uuid FROM patient_data WHERE pubpid = ?',
            [$pubpid]
        );
        $this->assertIsArray($record);
        return UuidRegistry::uuidToString($record['uuid']);
    }

    /**
     * Pluck the `resource.id` of each Bundle entry. Guarded shape-checks
     * keep PHPStan narrow; the Bundle shape is already validated by the
     * calling test via resourceType/type/entry assertions.
     *
     * @param array<array-key, mixed> $entries
     * @return list<string>
     */
    private function collectResourceIds(array $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $this->assertIsArray($entry);
            $this->assertArrayHasKey('resource', $entry);
            $this->assertIsArray($entry['resource']);
            $id = $entry['resource']['id'] ?? null;
            $this->assertIsString($id, 'Each Bundle entry resource must have a string id');
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * AllergyIntolerance.patient must be the canonical FHIR R4 shape "Patient/<uuid>".
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertCanonicalPatient(array $resource): void
    {
        $this->assertArrayHasKey('patient', $resource);
        $this->assertIsArray($resource['patient']);
        $this->assertArrayHasKey('reference', $resource['patient']);
        $this->assertSame(
            'Patient/' . $this->patientUuid,
            $resource['patient']['reference'],
            'AllergyIntolerance.patient must be the canonical FHIR reference Patient/{uuid}'
        );
    }

    private function assertOAuthUnauthorizedResponse(ResponseInterface $response): void
    {
        $this->assertEquals(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());

        $body = json_decode((string) $response->getBody()->getContents(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('error', $body);
        $this->assertArrayHasKey('message', $body);
        $this->assertIsString($body['message']);
        $this->assertStringContainsString(
            'denied the request',
            $body['message'],
            '401 should be an OAuth authorization denial, not a routing or server error'
        );
        $this->assertArrayNotHasKey('resourceType', $body, '401 body should not be a FHIR resource');
    }
}
