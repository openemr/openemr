<?php

/**
 * HTTP search and read tests for the FHIR CareTeam resource.
 *
 * CareTeamFhirApiTest covers the patient search and CareTeamFhirWriteApiTest covers POST and
 * PUT; this covers GET /fhir/CareTeam/:uuid and the other search paths of GET /fhir/CareTeam.
 * Two care teams are seeded through the API in setUp, one per patient and each with its own name
 * and status, so the search tests can check that a search finds the one it names and leaves the
 * other out.
 *
 * tearDown removes the care teams and the patients through the fixture manager, which matches
 * on the test-fixture patients and so owns only this suite's rows.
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

class CareTeamFhirReadApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/CareTeam';
    private const ABSENT_ID = '11111111-1111-1111-1111-111111111111';
    private const NAME_PREFIX = 'test-fixture CareTeam read';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $nameA;
    private string $nameB;
    private string $patientA;
    private string $patientB;
    private string $idA;
    private string $idB;

    /**
     * Seeds an active care team for one patient and an inactive one for another, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->patientA = $this->installPatient(0);
        $this->patientB = $this->installPatient(1);

        $suffix = bin2hex(random_bytes(4));
        $this->nameA = self::NAME_PREFIX . ' A ' . $suffix;
        $this->nameB = self::NAME_PREFIX . ' B ' . $suffix;
        $this->idA = $this->seedCareTeam($this->nameA, 'active', $this->patientA);
        $this->idB = $this->seedCareTeam($this->nameB, 'inactive', $this->patientB);
    }

    /**
     * Removes the care teams and patients, then revokes the token.
     */
    protected function tearDown(): void
    {
        // tearDown() still runs when setUp() failed part way, so each property is checked first.
        try {
            if (isset($this->fixtureManager)) {
                $this->fixtureManager->removeCareTeamFixtures();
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
     * Reading by id returns the care team with its name, status and subject.
     */
    public function testReadReturnsSeededCareTeam(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->idA);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededCareTeam($this->decodeJson($response), $this->idA, $this->nameA, 'active', $this->patientA);
    }

    /**
     * An _id search returns only the care team it names.
     */
    public function testSearchByIdReturnsOnlyThatCareTeam(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->idB])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededCareTeam($resources[0], $this->idB, $this->nameB, 'inactive', $this->patientB);
    }

    /**
     * A status search finds the care teams with that status and not the other one.
     */
    public function testSearchByStatusFindsOnlyMatchingCareTeam(): void
    {
        $active = $this->bundleIds($this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['status' => 'active'])
        ));
        $this->assertContains($this->idA, $active);
        $this->assertNotContains($this->idB, $active, 'An active search must not return the inactive care team');

        $inactive = $this->bundleIds($this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['status' => 'inactive'])
        ));
        $this->assertContains($this->idB, $inactive);
        $this->assertNotContains($this->idA, $inactive, 'An inactive search must not return the active care team');
    }

    /**
     * A search with no parameters includes both seeded care teams.
     */
    public function testSearchWithoutParametersIncludesSeededCareTeams(): void
    {
        $ids = $this->bundleIds($this->assertCollectionBundle($this->testClient->get(self::ENDPOINT)));
        $this->assertContains($this->idA, $ids);
        $this->assertContains($this->idB, $ids);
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->idA));
    }

    /**
     * Installs the patient fixture at the given position and returns its uuid.
     */
    private function installPatient(int $fixtureIndex): string
    {
        $patient = $this->fixtureManager->getPatientFixtures()[$fixtureIndex] ?? null;
        $this->assertIsArray($patient);
        $pubpid = $patient['pubpid'] ?? null;
        $this->assertIsString($pubpid);
        $this->fixtureManager->installSinglePatientFixture($patient);

        $record = QueryUtils::querySingleRow('SELECT uuid FROM patient_data WHERE pubpid = ?', [$pubpid]);
        $this->assertIsArray($record);
        return UuidRegistry::uuidToString($record['uuid']);
    }

    /**
     * POSTs a care team with the given name, status and patient and returns the id it was given.
     */
    private function seedCareTeam(string $name, string $status, string $patientUuid): string
    {
        $response = $this->testClient->post(self::ENDPOINT, [
            'resourceType' => 'CareTeam',
            'status' => $status,
            'name' => $name,
            'subject' => ['reference' => 'Patient/' . $patientUuid],
        ]);
        $body = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $response->getStatusCode(),
            'Seeding the care team should return 201. Body: ' . $body
        );
        $created = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $id = $created['uuid'] ?? null;
        $this->assertIsString($id);
        return $id;
    }

    /**
     * Asserts a seeded care team: type, id, name, status and subject.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededCareTeam(
        array $resource,
        string $id,
        string $name,
        string $status,
        string $patientUuid
    ): void {
        $this->assertSame('CareTeam', $resource['resourceType'] ?? null);
        $this->assertSame($id, $resource['id'] ?? null);
        $this->assertSame($name, $resource['name'] ?? null);
        $this->assertSame($status, $resource['status'] ?? null);
        $subject = $resource['subject'] ?? null;
        $this->assertIsArray($subject);
        $this->assertSame('Patient/' . $patientUuid, $subject['reference'] ?? null);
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
     * Returns the id of each CareTeam in a Bundle.
     *
     * @param array<array-key, mixed> $bundle
     * @return list<string>
     */
    private function bundleIds(array $bundle): array
    {
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            if (($resource['resourceType'] ?? null) !== 'CareTeam') {
                continue;
            }
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        return $ids;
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
