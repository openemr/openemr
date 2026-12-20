<?php

/**
 * HTTP search and read tests for the FHIR Goal resource.
 *
 * GoalFhirWriteApiTest covers POST and PUT; this covers GET /fhir/Goal and GET /fhir/Goal/:uuid.
 * A goal is seeded through the API in setUp, anchored to an encounter the same way the write
 * test does it, and is the goal every test looks for.
 *
 * A Goal id is not a uuid. It is a surrogate key, "<encounter uuid>-SK-<form id>", which the
 * service splits back into an encounter and a form before searching. The tests use the id the
 * POST returned, and also check that a key naming a real encounter but no such form finds nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Fariha Batool <farihabatool2023@gmail.com>
 * @copyright Copyright (c) 2026 Fariha Batool <farihabatool2023@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIREncounter;
use OpenEMR\Services\FHIR\FhirEncounterService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class GoalFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/Goal';
    private const ABSENT_ID = '11111111-1111-1111-1111-111111111111-SK-1';
    private const ABSENT_FORM_ID = '999999999';
    private const ENCOUNTER_EXTENSION_URL = 'http://hl7.org/fhir/StructureDefinition/encounter-associatedEncounter';
    private const DESCRIPTION_TEXT = 'test-fixture Healthy weight goal';
    private const DESCRIPTION_CODE = '129004';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $patientUuid;
    private string $encounterUuid;
    private string $goalId;

    /**
     * Encounters seeded beyond the one in setUp (the cross-patient test adds one for a second
     * patient). tearDown removes every entry so they do not leak between runs.
     *
     * @var list<string>
     */
    private array $extraEncounterUuids = [];

    /**
     * Seeds a patient, an encounter and a goal on that encounter, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $this->patientUuid = $this->resolvePatientUuid(0);
        $this->encounterUuid = $this->seedEncounter($this->patientUuid);
        $this->goalId = $this->seedGoal($this->patientUuid, $this->encounterUuid);
    }

    /**
     * Removes the seeded goals, encounters and patients, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->fixtureManager)) {
                $this->fixtureManager->removeGoalFixtures();
            }
            // This run's encounters only, so parallel workers keep theirs.
            foreach ($this->extraEncounterUuids as $extraUuid) {
                UuidRegistryCleanup::deleteEncounterAndCompanions($extraUuid);
            }
            $this->extraEncounterUuids = [];
            if (isset($this->encounterUuid)) {
                UuidRegistryCleanup::deleteEncounterAndCompanions($this->encounterUuid);
            }
            if (isset($this->fixtureManager)) {
                $this->fixtureManager->removePatientFixtures();
            }
        } finally {
            if (isset($this->testClient)) {
                try {
                    $this->testClient->cleanupRevokeAuth();
                } finally {
                    $this->testClient->cleanupClient();
                }
            }
        }
    }

    /**
     * The id the POST returns is a surrogate key built from the encounter, not a plain uuid.
     */
    public function testSeededIdIsEncounterSurrogateKey(): void
    {
        $this->assertStringStartsWith($this->encounterUuid . '-SK-', $this->goalId);
    }

    /**
     * A patient search returns the seeded goal.
     */
    public function testSearchByPatientIncludesSeededGoal(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('Goal', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->goalId) {
                $this->assertSeededGoal($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded goal');
    }

    /**
     * Searching by patient A must not return a goal owned by patient B.
     *
     * With only one patient's goal seeded, a server that ignored `?patient=` would still pass the
     * search test above. This seeds a goal for a second patient, on that patient's own encounter,
     * and checks patient A's search returns A's goal but not B's.
     */
    public function testSearchByPatientExcludesOtherPatientsGoal(): void
    {
        $patientBUuid = $this->resolvePatientUuid(1);
        $encounterBUuid = $this->seedEncounter($patientBUuid);
        $this->extraEncounterUuids[] = $encounterBUuid;
        $goalBId = $this->seedGoal($patientBUuid, $encounterBUuid);
        $this->assertNotSame($this->goalId, $goalBId, 'The two seeded goals must have distinct ids');

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        $this->assertContains($this->goalId, $ids, 'Patient A ?patient= search must include patient A goal');
        $this->assertNotContains($goalBId, $ids, 'Patient A ?patient= search must NOT include patient B goal');
    }

    /**
     * An _id search returns only the seeded goal.
     */
    public function testSearchByIdReturnsOnlySeededGoal(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->goalId])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededGoal($resources[0]);
    }

    /**
     * Reading by id returns the seeded goal.
     */
    public function testReadReturnsSeededGoal(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->goalId);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededGoal($this->decodeJson($response));
    }

    /**
     * A key with the seeded goal's real encounter but a form id that does not exist must not
     * fall back to returning the encounter's goal.
     */
    public function testReadWithRealEncounterAndAbsentFormReturnsNotFound(): void
    {
        $response = $this->testClient->getOne(
            self::ENDPOINT,
            $this->encounterUuid . '-SK-' . self::ABSENT_FORM_ID
        );
        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame([], $this->decodeJson($response));
    }

    /**
     * An _id search for an absent id returns an empty collection Bundle.
     */
    public function testSearchWithNoMatchReturnsEmptyBundle(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => self::ABSENT_ID])
        );
        $this->assertSame([], $bundle['entry'] ?? []);
    }

    /**
     * Reading an absent id returns 404 with an empty JSON array.
     */
    public function testReadAbsentIdReturnsNotFound(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, self::ABSENT_ID);
        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame([], $this->decodeJson($response));
    }

    /**
     * Searching without a token returns 401.
     */
    public function testSearchWithoutTokenReturnsUnauthorized(): void
    {
        $client = new ApiTestClient(self::baseUrl(), false);
        $this->assertUnauthorized($client->get(self::ENDPOINT));
    }

    /**
     * Reading without a token returns 401.
     */
    public function testReadWithoutTokenReturnsUnauthorized(): void
    {
        $client = new ApiTestClient(self::baseUrl(), false);
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->goalId));
    }

    /**
     * Returns the FHIR uuid of the fixture patient at the given index.
     */
    private function resolvePatientUuid(int $index): string
    {
        $patients = $this->fixtureManager->getPatientFixtures();
        $this->assertArrayHasKey($index, $patients, 'patients.php must seed enough patients for this test');
        $patient = $patients[$index];
        $this->assertIsArray($patient);
        $pubpid = $patient['pubpid'] ?? null;
        $this->assertIsString($pubpid, 'Patient fixture must carry a pubpid');
        $record = QueryUtils::querySingleRow(
            'SELECT uuid FROM patient_data WHERE pubpid = ?',
            [$pubpid]
        );
        $this->assertIsArray($record);
        return UuidRegistry::uuidToString($record['uuid']);
    }

    /**
     * Inserts an encounter for the patient through the FHIR service and returns its uuid.
     * A Goal write needs one: Goal has no encounter field, so it is passed as an extension.
     */
    private function seedEncounter(string $patientUuid): string
    {
        $raw = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/encounter.json'),
            true
        );
        $this->assertIsArray($raw);
        $payload = $raw[0];
        $this->assertIsArray($payload);
        $payload['subject'] = ['reference' => 'Patient/' . $patientUuid];

        $result = (new FhirEncounterService())->insert(new FHIREncounter($payload));
        $this->assertTrue(
            $result->isValid(),
            'Encounter insert (setup) failed: ' . json_encode($result->getValidationMessages())
        );
        $data = $result->getData();
        $this->assertIsArray($data);
        $encounter = $data[0] ?? null;
        $this->assertIsArray($encounter);
        $uuid = $encounter['euuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * POSTs the goal fixture for the patient on the encounter and returns the id it was given.
     */
    private function seedGoal(string $patientUuid, string $encounterUuid): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/goal.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['subject'] = ['reference' => 'Patient/' . $patientUuid];
        $fixture['extension'] = [[
            'url' => self::ENCOUNTER_EXTENSION_URL,
            'valueReference' => ['reference' => 'Encounter/' . $encounterUuid],
        ]];
        unset($fixture['id']);
        $body = [];
        foreach ($fixture as $key => $value) {
            $this->assertIsString($key);
            $body[$key] = $value;
        }

        $response = $this->testClient->post(self::ENDPOINT, $body);
        $responseBody = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $response->getStatusCode(),
            'Seeding the goal should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $id = $created['uuid'] ?? null;
        $this->assertIsString($id);
        return $id;
    }

    /**
     * Asserts the seeded goal: id, patient, lifecycle status and description text and code.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededGoal(array $resource): void
    {
        $this->assertSame('Goal', $resource['resourceType'] ?? null);
        $this->assertSame($this->goalId, $resource['id'] ?? null);
        $this->assertSame('active', $resource['lifecycleStatus'] ?? null);

        $subject = $resource['subject'] ?? null;
        $this->assertIsArray($subject);
        $this->assertSame('Patient/' . $this->patientUuid, $subject['reference'] ?? null);

        $description = $resource['description'] ?? null;
        $this->assertIsArray($description);
        $this->assertSame(self::DESCRIPTION_TEXT, $description['text'] ?? null);
        $codings = $description['coding'] ?? null;
        $this->assertIsArray($codings);
        $codes = [];
        foreach ($codings as $coding) {
            $this->assertIsArray($coding);
            $codes[] = $coding['code'] ?? null;
        }
        $this->assertContains(self::DESCRIPTION_CODE, $codes);
    }

    /**
     * Returns each entry's resource from a Bundle.
     *
     * @param array<array-key, mixed> $bundle
     * @return list<array<array-key, mixed>>
     */
    private function bundleResources(array $bundle): array
    {
        $entries = $bundle['entry'] ?? null;
        $this->assertIsArray($entries);
        $resources = [];
        foreach ($entries as $entry) {
            $this->assertIsArray($entry);
            $resource = $entry['resource'] ?? null;
            $this->assertIsArray($resource);
            $resources[] = $resource;
        }
        return $resources;
    }

    /**
     * Asserts a 200 collection Bundle and returns it decoded.
     *
     * @return array<array-key, mixed>
     */
    private function assertCollectionBundle(ResponseInterface $response): array
    {
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $bundle = $this->decodeJson($response);
        $this->assertSame('Bundle', $bundle['resourceType'] ?? null);
        $this->assertSame('collection', $bundle['type'] ?? null);
        return $bundle;
    }

    /**
     * Asserts the 401 body the OAuth layer returns, not a FHIR OperationOutcome.
     */
    private function assertUnauthorized(ResponseInterface $response): void
    {
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $body = $this->decodeJson($response);
        $this->assertArrayHasKey('error', $body);
        $message = $body['message'] ?? null;
        $this->assertIsString($message);
        $this->assertStringContainsString('denied the request', $message);
        $this->assertArrayNotHasKey('resourceType', $body);
    }

    /**
     * Decodes a JSON response body into an array.
     *
     * @return array<array-key, mixed>
     */
    private function decodeJson(ResponseInterface $response): array
    {
        $body = json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        return $body;
    }

    /**
     * Returns the API base URL from OPENEMR_BASE_URL_API, or https://localhost.
     */
    private static function baseUrl(): string
    {
        $baseUrl = getenv('OPENEMR_BASE_URL_API', true);
        return is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : 'https://localhost';
    }
}
