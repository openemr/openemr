<?php

/**
 * HTTP search and read tests for the FHIR MedicationRequest resource.
 *
 * MedicationRequestFhirWriteApiTest covers POST and PUT; this covers GET /fhir/MedicationRequest
 * and GET /fhir/MedicationRequest/:uuid. A prescription is seeded through the API in setUp, the
 * same way the write test does it, and is the request every test looks for.
 *
 * Reads go through PrescriptionService, which unions the prescriptions table with medication
 * entries from the lists table. Reading by id and searching by _id both filter that union by
 * uuid, so they are tested separately.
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
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class MedicationRequestFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/MedicationRequest';
    private const ABSENT_UUID = '11111111-1111-1111-1111-111111111111';
    private const RXNORM_CODE = '1049502';
    private const NOTE_TEXT = 'test-fixture medication request';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $patientUuid;
    private string $medicationRequestUuid;

    /**
     * Seeds a patient and a prescription, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $this->patientUuid = $this->resolvePatientUuid(0);
        $this->medicationRequestUuid = $this->seedMedicationRequest($this->patientUuid);
    }

    /**
     * Removes the seeded prescriptions and patients, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->fixtureManager)) {
                // Removes the prescriptions of every fixture patient, including the second
                // patient's request seeded by the cross-patient test, with their uuid_registry rows.
                $this->fixtureManager->removeMedicationRequestFixtures();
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
     * A patient search returns the seeded request.
     */
    public function testSearchByPatientIncludesSeededRequest(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('MedicationRequest', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->medicationRequestUuid) {
                $this->assertSeededRequest($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded medication request');
    }

    /**
     * Searching by patient A must not return a request owned by patient B.
     *
     * With only one patient's request seeded, a server that ignored `?patient=` would still pass
     * the search test above. This seeds a request for a second patient and checks patient A's
     * search returns A's request but not B's.
     */
    public function testSearchByPatientExcludesOtherPatientsRequest(): void
    {
        $requestBUuid = $this->seedMedicationRequest($this->resolvePatientUuid(1));
        $this->assertNotSame(
            $this->medicationRequestUuid,
            $requestBUuid,
            'The two seeded requests must have distinct uuids'
        );

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        $this->assertContains(
            $this->medicationRequestUuid,
            $ids,
            'Patient A ?patient= search must include patient A request'
        );
        $this->assertNotContains(
            $requestBUuid,
            $ids,
            'Patient A ?patient= search must NOT include patient B request'
        );
    }

    /**
     * An _id search returns only the seeded request.
     */
    public function testSearchByIdReturnsOnlySeededRequest(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->medicationRequestUuid])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededRequest($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded request.
     */
    public function testReadReturnsSeededRequest(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->medicationRequestUuid);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededRequest($this->decodeJson($response));
    }

    /**
     * An _id search for an absent uuid returns an empty collection Bundle.
     */
    public function testSearchWithNoMatchReturnsEmptyBundle(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => self::ABSENT_UUID])
        );
        $this->assertSame([], $bundle['entry'] ?? []);
    }

    /**
     * Reading an absent uuid returns 404 with an empty JSON array.
     */
    public function testReadAbsentUuidReturnsNotFound(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, self::ABSENT_UUID);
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->medicationRequestUuid));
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
     * POSTs the medication request fixture for the patient and returns the uuid it was given.
     */
    private function seedMedicationRequest(string $patientUuid): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/medication-request.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['subject'] = ['reference' => 'Patient/' . $patientUuid];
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
            'Seeding the medication request should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * Asserts the seeded request: id, status, intent, patient, RxNorm code and note.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededRequest(array $resource): void
    {
        $this->assertSame('MedicationRequest', $resource['resourceType'] ?? null);
        $this->assertSame($this->medicationRequestUuid, $resource['id'] ?? null);
        $this->assertSame('active', $resource['status'] ?? null);
        $this->assertSame('order', $resource['intent'] ?? null);

        $subject = $resource['subject'] ?? null;
        $this->assertIsArray($subject);
        $this->assertSame('Patient/' . $this->patientUuid, $subject['reference'] ?? null);

        $medication = $resource['medicationCodeableConcept'] ?? null;
        $this->assertIsArray($medication);
        $codings = $medication['coding'] ?? null;
        $this->assertIsArray($codings);
        $codes = [];
        foreach ($codings as $coding) {
            $this->assertIsArray($coding);
            $code = $coding['code'] ?? null;
            // A numeric code such as an RxNorm CUI can serialize as a JSON number, so compare as text.
            if (is_string($code) || is_int($code)) {
                $codes[] = (string) $code;
            }
        }
        $this->assertContains(self::RXNORM_CODE, $codes);

        $notes = $resource['note'] ?? null;
        $this->assertIsArray($notes);
        $note = $notes[0] ?? null;
        $this->assertIsArray($note);
        $this->assertSame(self::NOTE_TEXT, $note['text'] ?? null);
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
