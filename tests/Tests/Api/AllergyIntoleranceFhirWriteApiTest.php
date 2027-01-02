<?php

/**
 * FHIR AllergyIntolerance API (HTTP write) tests.
 *
 * Drives real HTTP POST/PUT through OAuth against /apis/default/fhir/AllergyIntolerance
 * so routing, scope enforcement, and serialization are exercised end to end —
 * the path the service-layer CRUD tests bypass.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class AllergyIntoleranceFhirWriteApiTest extends TestCase
{
    private const RESOURCE_URL = '/apis/default/fhir/AllergyIntolerance';
    private const RESOURCE_TYPE = 'AllergyIntolerance';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    /** @var array<string, mixed> */
    private array $fhirFixture;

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
        $patientUuid = UuidRegistry::uuidToString($patientRecord['uuid']);

        $fixtureData = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/allergy-intolerance.json'),
            true
        );
        $this->assertIsArray($fixtureData);
        $fixture = $fixtureData[0];
        $this->assertIsArray($fixture);
        $fixture['patient'] = ['reference' => 'Patient/' . $patientUuid];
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
        // setUp() assigns testClient before it fetches a token and fixtureManager after, so a
        // failed token fetch leaves fixtureManager uninitialized. PHPUnit still runs tearDown()
        // after a failed setUp(), and touching a typed property before initialization raises an
        // Error that aborts the rest of the cleanup -- taking the OAuth client teardown below
        // with it and leaking a registered client per failed run.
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
        // cleanupClient() goes in finally. setAuthTokenOrFail() can fail after getClient()
        // has already registered the OAuth client, and id_token is still null at that point,
        // so cleanupRevokeAuth() posts a logout with no id_token_hint. If that request throws,
        // the registered client outlives the run and every rerun leaves another behind.
        try {
            $this->testClient->cleanupRevokeAuth();
        } finally {
            $this->testClient->cleanupClient();
        }
    }

    public function testPostCreatesAllergyIntolerance(): void
    {
        $response = $this->testClient->post(self::RESOURCE_URL, $this->fhirFixture);
        $body = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $response->getStatusCode(),
            'POST ' . self::RESOURCE_URL . ' should return 201. Body: ' . $body
        );
        $contents = json_decode($body, true);
        $this->assertIsArray($contents, 'Create response should be a JSON object. Body: ' . $body);
        $this->assertArrayHasKey('uuid', $contents, 'Create response should carry the new resource uuid');
        $this->assertIsString($contents['uuid']);
    }

    public function testPutUpdatesAllergyIntolerance(): void
    {
        $createResponse = $this->testClient->post(self::RESOURCE_URL, $this->fhirFixture);
        $createBody = $createResponse->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_CREATED,
            $createResponse->getStatusCode(),
            'POST ' . self::RESOURCE_URL . ' should return 201. Body: ' . $createBody
        );
        $created = json_decode($createBody, true);
        $this->assertIsArray($created, 'Create response should be a JSON object. Body: ' . $createBody);
        $this->assertArrayHasKey('uuid', $created, 'Create response should carry the new resource id. Body: ' . $createBody);
        $id = $created['uuid'];
        $this->assertIsString($id);

        $updated = $this->fhirFixture;
        $updated['id'] = $id;
        $putResponse = $this->testClient->put(self::RESOURCE_URL, $id, $updated);
        $putBody = $putResponse->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_OK,
            $putResponse->getStatusCode(),
            'PUT ' . self::RESOURCE_URL . '/{id} should return 200. Body: ' . $putBody
        );
        // FhirServiceBase::update() re-shapes the stored row through parseOpenEMRRecord()
        // to build this body. A service that leaves that on FhirServiceBaseEmptyTrait
        // answers a successful PUT with null, which the status code alone does not reveal.
        $putContents = json_decode($putBody, true);
        $this->assertIsArray(
            $putContents,
            'PUT should answer with the updated resource, not a null body. Body: ' . $putBody
        );
        $this->assertSame(self::RESOURCE_TYPE, $putContents['resourceType'] ?? null);
        $this->assertSame($id, $putContents['id'] ?? null);
    }

    public function testPostWithoutPatientReturnsError(): void
    {
        $invalid = $this->fhirFixture;
        unset($invalid['patient']);
        $response = $this->testClient->post(self::RESOURCE_URL, $invalid);
        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'POST without patient should return 400. Body: ' . $response->getBody()->getContents()
        );
    }

    public function testPostWithTextOnlyReactionCanBeReadBack(): void
    {
        $fixture = $this->fhirFixture;
        $fixture['reaction'] = [
            [
                'manifestation' => [
                    ['text' => 'Itchy rash'],
                ],
            ],
        ];
        $response = $this->testClient->post(self::RESOURCE_URL, $fixture);
        $body = (string) $response->getBody()->getContents();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $body);
        $created = json_decode($body, true);
        $this->assertIsArray($created);
        $uuid = $created['uuid'] ?? null;
        $this->assertIsString($uuid);

        $readResponse = $this->testClient->get(self::RESOURCE_URL . '/' . $uuid);
        $this->assertSame(Response::HTTP_OK, $readResponse->getStatusCode());
        $resource = json_decode((string) $readResponse->getBody()->getContents(), true);
        $this->assertIsArray($resource);
        $reactions = $resource['reaction'] ?? null;
        $this->assertIsArray($reactions);
        $reaction = $reactions[0] ?? null;
        $this->assertIsArray($reaction);
        $manifestations = $reaction['manifestation'] ?? null;
        $this->assertIsArray($manifestations);
        $manifestation = $manifestations[0] ?? null;
        $this->assertIsArray($manifestation);
        $this->assertSame('Itchy rash', $manifestation['text'] ?? null);
    }

    public function testPostWithUnsupportedReactionSeverityReturnsError(): void
    {
        $fixture = $this->fhirFixture;
        $reactions = $fixture['reaction'] ?? null;
        $this->assertIsArray($reactions);
        $reaction = $reactions[0] ?? null;
        $this->assertIsArray($reaction);
        $reaction['severity'] = 'severe';
        $reactions[0] = $reaction;
        $fixture['reaction'] = $reactions;

        $response = $this->testClient->post(self::RESOURCE_URL, $fixture);
        $body = (string) $response->getBody()->getContents();
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $body);
        $this->assertStringContainsString('reaction.severity', $body);
    }
}
