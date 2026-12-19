<?php

/**
 * FHIR Appointment API (HTTP write) tests.
 *
 * Drives real HTTP POST through OAuth against /apis/default/fhir/Appointment so
 * routing, scope enforcement, and serialization are exercised end to end — the path
 * the service-layer CRUD tests bypass.
 *
 * Create only: there is no PUT /fhir/Appointment/{uuid} route, and FhirAppointmentService
 * implements no update path. Add a PUT test here when that route lands.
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
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class AppointmentFhirWriteApiTest extends TestCase
{
    private const RESOURCE_URL = '/apis/default/fhir/Appointment';
    private const ID_KEY = 'pc_uuid';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private FacilityFixtureManager $facilityFixtureManager;
    private string $facilityUuid;
    /** @var array<string, mixed> */
    private array $fhirFixture;

    protected function setUp(): void
    {
        $baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->testClient = new ApiTestClient($baseUrl, false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->facilityFixtureManager = new FacilityFixtureManager();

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

        $this->facilityFixtureManager->installFacilityFixtures();
        $facilityRow = QueryUtils::querySingleRow(
            "SELECT uuid FROM facility WHERE name LIKE 'test-fixture%' ORDER BY id DESC LIMIT 1",
            []
        );
        $this->assertIsArray($facilityRow);
        $facilityUuid = UuidRegistry::uuidToString($facilityRow['uuid']);
        $this->facilityUuid = $facilityUuid;

        $fixtureData = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/appointment.json'),
            true
        );
        $this->assertIsArray($fixtureData);
        $fixture = $fixtureData[0];
        $this->assertIsArray($fixture);
        $fixture['participant'] = [
            [
                'actor' => ['reference' => 'Patient/' . $patientUuid],
                'status' => 'accepted',
            ],
            [
                'actor' => ['reference' => 'Location/' . $facilityUuid],
                'status' => 'accepted',
            ],
        ];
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
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM openemr_postcalendar_events WHERE pc_hometext LIKE 'test-fixture%'"
        );
        if (isset($this->fixtureManager)) {
            $this->fixtureManager->removePatientFixtures();
        }
        // setUp() authenticates before this is assigned, so a failed token fetch leaves it
        // uninitialized; PHPUnit still runs tearDown(), and touching a typed property before
        // initialization raises an Error that skips the OAuth cleanup below it.
        if (isset($this->facilityFixtureManager)) {
            $this->facilityFixtureManager->removeInstalledFixtures();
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

    public function testPostCreatesAppointment(): void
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
        $this->assertArrayHasKey(self::ID_KEY, $contents, 'Create response should carry the new resource id');
        $this->assertIsString($contents[self::ID_KEY]);
    }

    public function testPostWithoutParticipantReturnsError(): void
    {
        $invalid = $this->fhirFixture;
        unset($invalid['participant']);
        $response = $this->testClient->post(self::RESOURCE_URL, $invalid);
        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'POST without participant should return 400. Body: ' . $response->getBody()->getContents()
        );
    }

    public function testPostRejectsNonServiceLocation(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE facility SET service_location = 0 WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($this->facilityUuid)]
        );

        $validLocationRow = QueryUtils::querySingleRow(
            "SELECT `uuid` FROM `facility` WHERE `name` LIKE 'test-fixture%' AND `uuid` <> ? "
            . 'AND `service_location` = 1 AND `inactive` = 0 ORDER BY `id` ASC LIMIT 1',
            [UuidRegistry::uuidToBytes($this->facilityUuid)]
        );
        $this->assertIsArray($validLocationRow);
        $this->assertIsString($validLocationRow['uuid'] ?? null);
        $invalid = $this->fhirFixture;
        $this->assertIsArray($invalid['participant']);
        $invalid['participant'][] = [
            'actor' => ['reference' => 'Location/' . UuidRegistry::uuidToString($validLocationRow['uuid'])],
            'status' => 'accepted',
        ];

        $response = $this->testClient->post(self::RESOURCE_URL, $invalid);
        $body = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'POST with a non-service Location should return 400 even when another service Location is present. Body: ' . $body
        );
        $contents = json_decode($body, true);
        $this->assertIsArray($contents);
        $validationErrors = $contents['validationErrors'] ?? null;
        $this->assertIsArray($validationErrors);
        $this->assertStringContainsString(
            'schedulable service location',
            json_encode($validationErrors, JSON_THROW_ON_ERROR)
        );
    }

    public function testPostRejectsMalformedLocationAlongsideValidLocation(): void
    {
        foreach (['Location/', 'Location', 'https://example.test/fhir/Location/'] as $reference) {
            $invalid = $this->fhirFixture;
            $this->assertIsArray($invalid['participant']);
            $invalid['participant'][] = [
                'actor' => ['reference' => $reference],
                'status' => 'accepted',
            ];

            $response = $this->testClient->post(self::RESOURCE_URL, $invalid);
            $this->assertSame(
                Response::HTTP_BAD_REQUEST,
                $response->getStatusCode(),
                'POST with malformed Location ' . $reference . ' should return 400. Body: ' . $response->getBody()->getContents()
            );
        }
    }

    public function testPostRejectsInactiveServiceLocation(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE facility SET inactive = 1 WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($this->facilityUuid)]
        );

        $response = $this->testClient->post(self::RESOURCE_URL, $this->fhirFixture);
        $body = $response->getBody()->getContents();
        $this->assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
            'POST with an inactive Location should return 400. Body: ' . $body
        );
        $contents = json_decode($body, true);
        $this->assertIsArray($contents);
        $validationErrors = $contents['validationErrors'] ?? null;
        $this->assertIsArray($validationErrors);
        $this->assertStringContainsString(
            'schedulable service location',
            json_encode($validationErrors, JSON_THROW_ON_ERROR)
        );
    }
}
