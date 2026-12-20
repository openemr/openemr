<?php

/**
 * FHIR Appointment API (HTTP read) tests.
 *
 * AppointmentFhirWriteApiTest covers POST; this covers GET /fhir/Appointment and
 * GET /fhir/Appointment/:uuid. An appointment is seeded through the same POST route in
 * setUp, so every read assertion is checked against what the write path stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <176978140+caazzi@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FacilityFixtureManager;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class AppointmentFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/Appointment';
    private const ABSENT_ID = '11111111-1111-1111-1111-111111111111';
    private const APPOINTMENT_TYPE_CODE = 'office_visit';
    private const DURATION_SECONDS = 1800;

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private FacilityFixtureManager $facilityFixtureManager;
    private string $patientUuid;
    private string $facilityUuid;
    private string $appointmentId;

    /**
     * Installs a patient and a facility, seeds an appointment for them through the API, and
     * gets an access token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $this->patientUuid = $this->resolvePatientUuid(0);

        $this->facilityFixtureManager = new FacilityFixtureManager();
        $this->facilityFixtureManager->installFacilityFixtures();
        $this->facilityUuid = $this->resolveFacilityUuid();

        $this->appointmentId = $this->seedAppointment($this->patientUuid, $this->facilityUuid);
    }

    /**
     * Removes the seeded appointments, patients and facilities, then revokes the token.
     */
    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() fails part way, so every property is
        // checked before it is used. The appointments go first so no row names a patient or
        // facility that is about to be deleted.
        try {
            // The FHIR POST route registers each appointment UUID with no table association,
            // so its uuid_registry row has an empty table_name. Remove those rows while the
            // appointments that own the UUIDs still exist.
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                    DELETE FROM uuid_registry
                    WHERE uuid IN (
                        SELECT uuid
                        FROM openemr_postcalendar_events
                        WHERE pc_hometext LIKE 'test-fixture%'
                    )
                    SQL
            );
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM openemr_postcalendar_events WHERE pc_hometext LIKE 'test-fixture%'"
            );
            if (isset($this->fixtureManager)) {
                $this->fixtureManager->removePatientFixtures();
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
     * A patient search returns the seeded appointment.
     */
    public function testSearchByPatientIncludesSeededAppointment(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $found = false;
        foreach ($this->bundleResources($bundle) as $resource) {
            $this->assertSame('Appointment', $resource['resourceType'] ?? null);
            if (($resource['id'] ?? null) === $this->appointmentId) {
                $this->assertSeededAppointment($resource);
                $found = true;
            }
        }
        $this->assertTrue($found, 'The search must include the seeded appointment');
    }

    /**
     * Searching by patient A must not return an appointment owned by patient B.
     *
     * With only one patient's appointment seeded, a server that ignored `?patient=` would still
     * pass the search test above. This seeds an appointment for a second patient and checks
     * patient A's search returns A's appointment but not B's.
     */
    public function testSearchByPatientExcludesOtherPatientsAppointment(): void
    {
        $appointmentBId = $this->seedAppointment($this->resolvePatientUuid(1), $this->facilityUuid);
        $this->assertNotSame($this->appointmentId, $appointmentBId, 'The two seeded appointments must have distinct ids');

        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientUuid])
        );
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            $id = $resource['id'] ?? null;
            $this->assertIsString($id);
            $ids[] = $id;
        }
        $this->assertContains($this->appointmentId, $ids, 'Patient A ?patient= search must include patient A appointment');
        $this->assertNotContains($appointmentBId, $ids, 'Patient A ?patient= search must NOT include patient B appointment');
    }

    /**
     * An _id search returns only the seeded appointment.
     */
    public function testSearchByIdReturnsOnlySeededAppointment(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->appointmentId])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededAppointment($resources[0]);
    }

    /**
     * Reading by uuid returns the seeded appointment.
     */
    public function testReadReturnsSeededAppointment(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->appointmentId);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededAppointment($this->decodeJson($response));
    }

    /**
     * Reading an absent uuid returns 404 with an empty JSON array.
     */
    public function testReadAbsentIdReturnsNotFound(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, self::ABSENT_ID);
        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame([], $this->decodeJson($response));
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
     * Returns the uuid of the facility fixture installed in setUp.
     */
    private function resolveFacilityUuid(): string
    {
        $record = QueryUtils::querySingleRow(
            "SELECT uuid FROM facility WHERE name LIKE 'test-fixture%' ORDER BY id DESC LIMIT 1",
            []
        );
        $this->assertIsArray($record);
        return UuidRegistry::uuidToString($record['uuid']);
    }

    /**
     * POSTs the appointment fixture for the patient and facility and returns the id it was given.
     */
    private function seedAppointment(string $patientUuid, string $facilityUuid): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/appointment.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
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
            'Seeding the appointment should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $id = $created['pc_uuid'] ?? null;
        $this->assertIsString($id);
        return $id;
    }

    /**
     * Asserts the seeded appointment: id, status, type, patient participant, start and end.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededAppointment(array $resource): void
    {
        $this->assertSame('Appointment', $resource['resourceType'] ?? null);
        $this->assertSame($this->appointmentId, $resource['id'] ?? null);
        $this->assertSame('booked', $resource['status'] ?? null);

        $type = $resource['appointmentType'] ?? null;
        $this->assertIsArray($type);
        $codings = $type['coding'] ?? null;
        $this->assertIsArray($codings);
        $codes = [];
        foreach ($codings as $coding) {
            $this->assertIsArray($coding);
            $codes[] = $coding['code'] ?? null;
        }
        $this->assertContains(self::APPOINTMENT_TYPE_CODE, $codes);

        $this->assertContains(
            'Patient/' . $this->patientUuid,
            $this->participantReferences($resource),
            'The appointment must name the patient it was seeded for'
        );

        $start = $resource['start'] ?? null;
        $end = $resource['end'] ?? null;
        $this->assertIsString($start, 'The appointment must carry a start instant');
        $this->assertIsString($end, 'The appointment must carry an end instant');
        $startTimestamp = strtotime($start);
        $endTimestamp = strtotime($end);
        $this->assertIsInt($startTimestamp);
        $this->assertIsInt($endTimestamp);
        $this->assertSame(
            self::DURATION_SECONDS,
            $endTimestamp - $startTimestamp,
            'The read appointment must keep the duration the write path stored'
        );
    }

    /**
     * Returns the actor references of every participant in order.
     *
     * @param array<array-key, mixed> $resource
     * @return list<string>
     */
    private function participantReferences(array $resource): array
    {
        $participants = $resource['participant'] ?? null;
        $this->assertIsArray($participants);
        $references = [];
        foreach ($participants as $participant) {
            $this->assertIsArray($participant);
            $actor = $participant['actor'] ?? null;
            $this->assertIsArray($actor);
            $reference = $actor['reference'] ?? null;
            $this->assertIsString($reference);
            $references[] = $reference;
        }
        return $references;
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
