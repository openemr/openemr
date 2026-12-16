<?php

/**
 * HTTP search and read tests for the FHIR PractitionerRole resource.
 *
 * PractitionerRoleFhirWriteApiTest covers POST and PUT; this covers GET /fhir/PractitionerRole and
 * GET /fhir/PractitionerRole/:uuid. A role linking a fixture practitioner to a fixture facility is
 * seeded through the API in setUp, the same way the write test does it, and is the role every
 * test looks for.
 *
 * PractitionerRole is not in the patient compartment, so the cross-owner check here uses the
 * `practitioner` search parameter: a role seeded for a second practitioner must not come back
 * when searching by the first. A role's id is the uuid of its provider_id marker row in
 * facility_user_ids, and only one marker may exist per practitioner and facility, so the second
 * role uses a different practitioner on the same facility.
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
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Tests\Fixtures\PractitionerFixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class PractitionerRoleFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/PractitionerRole';
    private const ABSENT_UUID = '11111111-1111-1111-1111-111111111111';
    private const NUCC_SYSTEM = 'http://nucc.org/provider-taxonomy';
    private const ROLE_CODE = '103T00000X';
    private const SPECIALTY_CODE = '101Y00000X';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private PractitionerFixtureManager $practitionerFixtureManager;
    private FacilityFixtureManager $facilityFixtureManager;
    private string $practitionerUuid;
    private string $facilityUuid;
    private string $practitionerRoleUuid;

    /**
     * Seeds fixture practitioners and a facility, a role linking the first practitioner to the
     * facility, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->practitionerFixtureManager = new PractitionerFixtureManager();
        $this->facilityFixtureManager = new FacilityFixtureManager();

        $this->practitionerFixtureManager->installPractitionerFixtures();
        $this->practitionerUuid = $this->resolvePractitionerUuid(0);

        $this->facilityFixtureManager->installFacilityFixtures();
        $facilityRow = QueryUtils::querySingleRow(
            "SELECT uuid FROM facility WHERE name LIKE 'test-fixture%' ORDER BY id DESC LIMIT 1",
            []
        );
        $this->assertIsArray($facilityRow);
        $this->facilityUuid = UuidRegistry::uuidToString($facilityRow['uuid']);

        $this->practitionerRoleUuid = $this->seedPractitionerRole($this->practitionerUuid);
    }

    /**
     * Removes the seeded roles, practitioners and facility, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used.
        try {
            if (isset($this->fixtureManager)) {
                // Removes the facility_user_ids rows of every test-fixture practitioner, including
                // the second practitioner's role from the cross-practitioner test.
                $this->fixtureManager->removePractitionerRoleFixtures();
            }
            if (isset($this->practitionerFixtureManager)) {
                $this->practitionerFixtureManager->removePractitionerFixtures();
            }
            if (isset($this->facilityFixtureManager)) {
                $this->facilityFixtureManager->removeInstalledFixtures();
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
     * A practitioner search returns the seeded role.
     */
    public function testSearchByPractitionerIncludesSeededRole(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['practitioner' => $this->practitionerUuid])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('PractitionerRole', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->practitionerRoleUuid) {
                $this->assertSeededRole($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded practitioner role');
    }

    /**
     * Searching by practitioner A must not return a role held by practitioner B.
     *
     * With only one practitioner's role seeded, a server that ignored `?practitioner=` would still
     * pass the search test above. This seeds a role for a second practitioner on the same
     * facility and checks practitioner A's search returns A's role but not B's.
     */
    public function testSearchByPractitionerExcludesOtherPractitionersRole(): void
    {
        $roleBUuid = $this->seedPractitionerRole($this->resolvePractitionerUuid(1));
        $this->assertNotSame(
            $this->practitionerRoleUuid,
            $roleBUuid,
            'The two seeded roles must have distinct uuids'
        );

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['practitioner' => $this->practitionerUuid])
        );
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        $this->assertContains(
            $this->practitionerRoleUuid,
            $ids,
            'Practitioner A ?practitioner= search must include practitioner A role'
        );
        $this->assertNotContains(
            $roleBUuid,
            $ids,
            'Practitioner A ?practitioner= search must NOT include practitioner B role'
        );
    }

    /**
     * An _id search returns only the seeded role.
     */
    public function testSearchByIdReturnsOnlySeededRole(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->practitionerRoleUuid])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededRole($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded role.
     */
    public function testReadReturnsSeededRole(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->practitionerRoleUuid);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededRole($this->decodeJson($response));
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
        $this->assertUnauthorized($client->getOne(self::ENDPOINT, $this->practitionerRoleUuid));
    }

    /**
     * Returns the uuid of a fixture practitioner with an NPI, newest first; index 0 is the one
     * PractitionerRoleFhirWriteApiTest uses.
     */
    private function resolvePractitionerUuid(int $offset): string
    {
        $row = QueryUtils::querySingleRow(
            "SELECT uuid FROM users WHERE fname LIKE 'test-fixture-%' "
            . "AND npi IS NOT NULL AND npi != '' ORDER BY id DESC LIMIT 1 OFFSET " . $offset,
            []
        );
        $this->assertIsArray($row, 'practitioners.php must seed enough practitioners with an NPI');
        return UuidRegistry::uuidToString($row['uuid']);
    }

    /**
     * POSTs the practitioner role fixture for the practitioner on the seeded facility and returns
     * the uuid it was given.
     */
    private function seedPractitionerRole(string $practitionerUuid): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/practitioner-role.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['practitioner'] = ['reference' => 'Practitioner/' . $practitionerUuid];
        $fixture['organization'] = ['reference' => 'Organization/' . $this->facilityUuid];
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
            'Seeding the practitioner role should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);
        return $uuid;
    }

    /**
     * Asserts the seeded role: id, practitioner and organization references, and the role and
     * specialty codes.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededRole(array $resource): void
    {
        $this->assertSame('PractitionerRole', $resource['resourceType'] ?? null);
        $this->assertSame($this->practitionerRoleUuid, $resource['id'] ?? null);

        $practitioner = $resource['practitioner'] ?? null;
        $this->assertIsArray($practitioner);
        $this->assertSame('Practitioner/' . $this->practitionerUuid, $practitioner['reference'] ?? null);

        $organization = $resource['organization'] ?? null;
        $this->assertIsArray($organization);
        $this->assertSame('Organization/' . $this->facilityUuid, $organization['reference'] ?? null);

        // The fixture's code is the role and its specialty is the specialty; each must read back
        // in its own element as a NUCC Coding object, not a bare code string.
        $this->assertSame([self::ROLE_CODE], $this->nuccCodes($resource['code'] ?? null));
        $this->assertSame([self::SPECIALTY_CODE], $this->nuccCodes($resource['specialty'] ?? null));
    }

    /**
     * Returns the NUCC codes from a list of CodeableConcepts, asserting every coding is an object
     * with the NUCC system.
     *
     * @return list<string>
     */
    private function nuccCodes(mixed $concepts): array
    {
        $this->assertIsArray($concepts);
        $codes = [];
        foreach ($concepts as $concept) {
            $this->assertIsArray($concept);
            $codings = $concept['coding'] ?? null;
            $this->assertIsArray($codings);
            foreach ($codings as $coding) {
                $this->assertIsArray($coding, 'Each coding must be an object, not a bare code string');
                $this->assertSame(self::NUCC_SYSTEM, $coding['system'] ?? null);
                $code = $coding['code'] ?? null;
                $this->assertIsString($code);
                $codes[] = $code;
            }
        }
        return $codes;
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
