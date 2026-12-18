<?php

/**
 * HTTP search and read tests for the FHIR Medication resource.
 *
 * MedicationFhirWriteApiTest covers POST and PUT; this covers GET /fhir/Medication and
 * GET /fhir/Medication/:uuid. A medication is seeded through the API in setUp from
 * Fixtures/FHIR/medication.json, the same way the write test does it, and is the medication
 * every test looks for.
 *
 * Medication is master data (the `drugs` table) and only supports the `_id` and
 * `_lastUpdated` search parameters, so the cross-record check seeds a second medication and
 * checks an `_id` search for the first does not return it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    slvs26 <295205420+slvs26@users.noreply.github.com>
 * @copyright Copyright (c) 2026 slvs26 <295205420+slvs26@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class MedicationFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/Medication';
    private const ABSENT_UUID = '11111111-1111-1111-1111-111111111111';
    private const RXNORM_SYSTEM = 'http://www.nlm.nih.gov/research/umls/rxnorm';
    private const RXNORM_CODE = '1049502';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $medicationUuid;

    /**
     * Seeds a medication from the fixture and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();

        $this->medicationUuid = $this->seedMedication($this->loadFixture());
    }

    /**
     * Removes the seeded medications, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->fixtureManager)) {
                // Removes every drugs row named test-fixture-%, including the second
                // medication from the cross-record test.
                $this->fixtureManager->removeMedicationFixtures();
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
     * A search with no parameters includes the seeded medication.
     */
    public function testSearchIncludesSeededMedication(): void
    {
        $bundle = $this->assertCollectionBundle($this->testClient->get(self::ENDPOINT));
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('Medication', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->medicationUuid) {
                $this->assertSeededMedication($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded medication');
    }

    /**
     * An _id search returns only the seeded medication, not a second one.
     *
     * With only one medication seeded, a server that ignored `?_id=` could still return a
     * single entry. This seeds a second medication first and checks the search for the first
     * returns exactly that one.
     */
    public function testSearchByIdReturnsOnlySeededMedication(): void
    {
        $other = $this->loadFixture();
        $other['code'] = [
            'coding' => [[
                'system' => self::RXNORM_SYSTEM,
                'code' => '197361',
                'display' => 'test-fixture-medication-002',
            ]],
            'text' => 'test-fixture-medication-002',
        ];
        $otherUuid = $this->seedMedication($other);
        $this->assertNotSame($this->medicationUuid, $otherUuid, 'The two seeded medications must have distinct uuids');

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->medicationUuid])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededMedication($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded medication.
     */
    public function testReadReturnsSeededMedication(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->medicationUuid);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededMedication($this->decodeJson($response));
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->medicationUuid));
    }

    /**
     * Returns the first medication fixture without an id, ready to POST.
     *
     * @return array<string, mixed>
     */
    private function loadFixture(): array
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/medication.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        unset($fixture['id']);
        $body = [];
        foreach ($fixture as $key => $value) {
            $this->assertIsString($key);
            $body[$key] = $value;
        }
        return $body;
    }

    /**
     * POSTs a medication and returns the uuid it was given.
     *
     * @param array<string, mixed> $body
     */
    private function seedMedication(array $body): string
    {
        $response = $this->testClient->post(self::ENDPOINT, $body);
        $responseBody = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $response->getStatusCode(),
            'Seeding the medication should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * Asserts the seeded medication: id, status and RxNorm code.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededMedication(array $resource): void
    {
        $this->assertSame('Medication', $resource['resourceType'] ?? null);
        $this->assertSame($this->medicationUuid, $resource['id'] ?? null);
        $this->assertSame('active', $resource['status'] ?? null);

        $code = $resource['code'] ?? null;
        $this->assertIsArray($code);
        $codings = $code['coding'] ?? null;
        $this->assertIsArray($codings);
        $coding = $codings[0] ?? null;
        $this->assertIsArray($coding);
        $this->assertSame(self::RXNORM_SYSTEM, $coding['system'] ?? null);
        $this->assertSame(self::RXNORM_CODE, $coding['code'] ?? null);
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
