<?php

/**
 * HTTP search and read tests for the FHIR Person resource.
 *
 * PersonFhirWriteApiTest covers POST and PUT; this covers GET /fhir/Person and
 * GET /fhir/Person/:uuid. A person is seeded through the API in setUp from
 * Fixtures/FHIR/persons.json, the same way the write test does it, and is the person every
 * test looks for.
 *
 * Person is backed by the `users` table and is not in the patient compartment, so the
 * cross-record check uses the `family` search parameter: a second person with a different
 * family name must not come back when searching by the first one's.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    slvs26 <295205420+slvs26@users.noreply.github.com>
 * @copyright Copyright (c) 2026 slvs26 <295205420+slvs26@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Tests\Fixtures\PractitionerFixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class PersonFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/Person';
    private const ABSENT_UUID = '11111111-1111-1111-1111-111111111111';
    private const FAMILY = 'test-fixture-PersonLast';
    private const GIVEN = 'test-fixture-PersonFirst';
    private const EMAIL = 'test-fixture-person@example.invalid';
    // A family name that the FHIR string search for FAMILY (a "starts with" match) does not match.
    private const OTHER_FAMILY = 'test-fixture-OtherLast';

    private ApiTestClient $testClient;
    private PractitionerFixtureManager $practitionerFixtureManager;
    private string $personUuid;

    /**
     * Seeds a person from the fixture and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        // Person writes go to the `users` table, which the practitioner fixture cleanup covers.
        $this->practitionerFixtureManager = new PractitionerFixtureManager();

        $this->personUuid = $this->seedPerson($this->loadFixture());
    }

    /**
     * Removes the seeded persons, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->practitionerFixtureManager)) {
                // Removes every users row whose fname starts with test-fixture, including the
                // second person from the cross-record test.
                $this->practitionerFixtureManager->removePractitionerFixtures();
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
     * A family name search returns the seeded person.
     */
    public function testSearchByFamilyIncludesSeededPerson(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['family' => self::FAMILY])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('Person', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->personUuid) {
                $this->assertSeededPerson($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded person');
    }

    /**
     * Searching by person A's family name must not return person B.
     *
     * With only one person seeded, a server that ignored `?family=` would still pass the search
     * test above. This seeds a second person with another family name and checks the search
     * returns A but not B.
     */
    public function testSearchByFamilyExcludesOtherPerson(): void
    {
        $other = $this->loadFixture();
        $other['identifier'] = [[
            'system' => 'http://hl7.org/fhir/sid/us-npi',
            'value' => '1112223335',
        ]];
        $other['name'] = [[
            'use' => 'official',
            'family' => self::OTHER_FAMILY,
            'given' => ['test-fixture-OtherFirst'],
        ]];
        $otherUuid = $this->seedPerson($other);
        $this->assertNotSame($this->personUuid, $otherUuid, 'The two seeded persons must have distinct uuids');

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['family' => self::FAMILY])
        );
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        $this->assertContains($this->personUuid, $ids, '?family= search must include person A');
        $this->assertNotContains($otherUuid, $ids, '?family= search must NOT include person B');
    }

    /**
     * An _id search returns only the seeded person.
     */
    public function testSearchByIdReturnsOnlySeededPerson(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->personUuid])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededPerson($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded person.
     */
    public function testReadReturnsSeededPerson(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->personUuid);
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->personUuid));
    }

    /**
     * Returns the first person fixture without its id, ready to POST.
     *
     * @return array<string, mixed>
     */
    private function loadFixture(): array
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/persons.json'),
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
     * POSTs a person and returns the uuid it was given.
     *
     * @param array<string, mixed> $body
     */
    private function seedPerson(array $body): string
    {
        $response = $this->testClient->post(self::ENDPOINT, $body);
        $responseBody = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $response->getStatusCode(),
            'Seeding the person should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * Asserts the seeded person: id, active flag, name and email.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededPerson(array $resource): void
    {
        $this->assertSame('Person', $resource['resourceType'] ?? null);
        $this->assertSame($this->personUuid, $resource['id'] ?? null);
        $this->assertTrue($resource['active'] ?? null);

        $names = $resource['name'] ?? null;
        $this->assertIsArray($names);
        $name = $names[0] ?? null;
        $this->assertIsArray($name);
        $this->assertSame(self::FAMILY, $name['family'] ?? null);
        $given = $name['given'] ?? null;
        $this->assertIsArray($given);
        $this->assertContains(self::GIVEN, $given);

        $emails = [];
        $telecoms = $resource['telecom'] ?? null;
        $this->assertIsArray($telecoms);
        foreach ($telecoms as $telecom) {
            $this->assertIsArray($telecom);
            if (($telecom['system'] ?? null) === 'email') {
                $emails[] = $telecom['value'] ?? null;
            }
        }
        $this->assertSame([self::EMAIL], $emails);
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
