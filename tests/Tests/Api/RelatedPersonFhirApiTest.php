<?php

/**
 * HTTP search and read tests for the FHIR RelatedPerson resource.
 *
 * RelatedPersonFhirWriteApiTest covers POST and PUT; this covers GET /fhir/RelatedPerson and
 * GET /fhir/RelatedPerson/:uuid. A related person (the patient's mother) is seeded through the
 * API in setUp, the same way the write test does it, and is the person every test looks for.
 *
 * Reads go through ContactRelationService::searchPatientRelationships(), which joins person,
 * contact_relation and patient_data and folds the telecom and address rows into one record per
 * person. Reading by id and searching by _id both filter on the person's uuid.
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

final class RelatedPersonFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/RelatedPerson';
    private const ABSENT_UUID = '11111111-1111-1111-1111-111111111111';
    private const RELATIONSHIP_CODE = 'MTH';
    private const FAMILY_NAME = 'test-fixture-RelatedLast';
    private const GIVEN_NAME = 'test-fixture-RelatedFirst';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $patientUuid;
    private string $relatedPersonUuid;

    /**
     * Seeds a patient and a related person, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $this->patientUuid = $this->resolvePatientUuid(0);
        $this->relatedPersonUuid = $this->seedRelatedPerson($this->patientUuid);
    }

    /**
     * Removes the seeded related people and patients, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->fixtureManager)) {
                // Removes every test-fixture person with their contact, relation, telecom and
                // address rows, including the second patient's person from the cross-patient test.
                $this->fixtureManager->removeRelatedPersonFixtures();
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
     * A patient search returns the seeded related person.
     */
    public function testSearchByPatientIncludesSeededPerson(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('RelatedPerson', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->relatedPersonUuid) {
                $this->assertSeededPerson($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded related person');
    }

    /**
     * Searching by patient A must not return a person related to patient B.
     *
     * With only one patient's related person seeded, a server that ignored `?patient=` would
     * still pass the search test above. This seeds a related person for a second patient and
     * checks patient A's search returns A's person but not B's.
     */
    public function testSearchByPatientExcludesOtherPatientsPerson(): void
    {
        // PersonService rejects a person with the same first name, last name and birth date as
        // an existing one, so patient B's person gets its own first name. It keeps the
        // test-fixture- prefix so removeRelatedPersonFixtures() still deletes it.
        $personBUuid = $this->seedRelatedPerson($this->resolvePatientUuid(1), self::GIVEN_NAME . '-B');
        $this->assertNotSame(
            $this->relatedPersonUuid,
            $personBUuid,
            'The two seeded related people must have distinct uuids'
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
            $this->relatedPersonUuid,
            $ids,
            'Patient A ?patient= search must include patient A related person'
        );
        $this->assertNotContains(
            $personBUuid,
            $ids,
            'Patient A ?patient= search must NOT include patient B related person'
        );
    }

    /**
     * An _id search returns only the seeded related person.
     */
    public function testSearchByIdReturnsOnlySeededPerson(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->relatedPersonUuid])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededPerson($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded related person.
     */
    public function testReadReturnsSeededPerson(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->relatedPersonUuid);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededPerson($this->decodeJson($response));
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->relatedPersonUuid));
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
     * POSTs the related person fixture for the patient and returns the uuid it was given.
     * A given name, when passed, replaces the fixture's.
     */
    private function seedRelatedPerson(string $patientUuid, ?string $givenName = null): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/related-person.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['patient'] = ['reference' => 'Patient/' . $patientUuid];
        if ($givenName !== null) {
            $fixture['name'] = [[
                'use' => 'official',
                'family' => self::FAMILY_NAME,
                'given' => [$givenName],
            ]];
        }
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
            'Seeding the related person should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * Asserts the seeded related person: id, patient, relationship code and name.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededPerson(array $resource): void
    {
        $this->assertSame('RelatedPerson', $resource['resourceType'] ?? null);
        $this->assertSame($this->relatedPersonUuid, $resource['id'] ?? null);

        $patient = $resource['patient'] ?? null;
        $this->assertIsArray($patient);
        $this->assertSame('Patient/' . $this->patientUuid, $patient['reference'] ?? null);

        $relationships = $resource['relationship'] ?? null;
        $this->assertIsArray($relationships);
        $codes = [];
        foreach ($relationships as $relationship) {
            $this->assertIsArray($relationship);
            $codings = $relationship['coding'] ?? null;
            $this->assertIsArray($codings);
            foreach ($codings as $coding) {
                $this->assertIsArray($coding);
                $codes[] = $coding['code'] ?? null;
            }
        }
        $this->assertContains(self::RELATIONSHIP_CODE, $codes);

        $names = $resource['name'] ?? null;
        $this->assertIsArray($names);
        $name = $names[0] ?? null;
        $this->assertIsArray($name);
        $this->assertSame(self::FAMILY_NAME, $name['family'] ?? null);
        $given = $name['given'] ?? null;
        $this->assertIsArray($given);
        $this->assertContains(self::GIVEN_NAME, $given);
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
