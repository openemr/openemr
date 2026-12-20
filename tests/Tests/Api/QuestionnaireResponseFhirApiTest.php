<?php

/**
 * HTTP search and read tests for the FHIR QuestionnaireResponse resource.
 *
 * QuestionnaireResponseFhirWriteApiTest covers POST and PUT; this covers
 * GET /fhir/QuestionnaireResponse and GET /fhir/QuestionnaireResponse/:uuid. Two responses are
 * seeded through the API in setUp, each for its own patient and its own questionnaire, so the
 * search tests can check that a search finds the one it names and leaves the other out.
 *
 * The questionnaire repository keys a questionnaire by its title, so every title carries random
 * bytes per run and tearDown deletes this run's rows by exact title, never by a shared prefix.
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
use OpenEMR\Services\QuestionnaireService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class QuestionnaireResponseFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/QuestionnaireResponse';
    private const ABSENT_ID = '11111111-1111-1111-1111-111111111111';
    private const TITLE_PREFIX = 'test-fixture QR read';
    private const ANSWER = 'test-fixture Answer';

    private ApiTestClient $testClient;
    private FixtureManager $fixtureManager;
    private string $titleA;
    private string $titleB;
    private string $questionnaireA;
    private string $questionnaireB;
    private string $patientA;
    private string $patientB;
    private string $idA;
    private string $idB;

    /**
     * Seeds two questionnaires and two responses, one per patient, and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $patients = $this->fixtureManager->getPatientFixtures();
        $this->patientA = $this->patientUuid($patients, 0);
        $this->patientB = $this->patientUuid($patients, 1);

        $suffix = bin2hex(random_bytes(4));
        $this->titleA = self::TITLE_PREFIX . ' A ' . $suffix;
        $this->titleB = self::TITLE_PREFIX . ' B ' . $suffix;
        $this->questionnaireA = $this->installQuestionnaire($this->titleA);
        $this->questionnaireB = $this->installQuestionnaire($this->titleB);

        $this->idA = $this->seedResponse($this->questionnaireA, $this->patientA);
        $this->idB = $this->seedResponse($this->questionnaireB, $this->patientB);
    }

    /**
     * Removes this run's responses and questionnaires by exact title, then the patients and the token.
     */
    protected function tearDown(): void
    {
        // tearDown() still runs when setUp() failed part way, so each property is checked first.
        // Exact titles, not the shared prefix: another worker running this suite keeps its rows.
        try {
            foreach ([$this->titleA ?? null, $this->titleB ?? null] as $title) {
                if ($title === null) {
                    continue;
                }
                // saveQuestionnaireResource() gives every new questionnaire a dashboard assignment.
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM content_assignments WHERE resource_type = 'questionnaire' AND resource_id IN "
                    . '(SELECT id FROM questionnaire_repository WHERE name = ?)',
                    [$title]
                );
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM uuid_registry WHERE uuid IN '
                    . '(SELECT uuid FROM questionnaire_response WHERE questionnaire_name = ?)',
                    [$title]
                );
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM questionnaire_response WHERE questionnaire_name = ?',
                    [$title]
                );
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM uuid_registry WHERE uuid IN '
                    . '(SELECT uuid FROM questionnaire_repository WHERE name = ?)',
                    [$title]
                );
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM questionnaire_repository WHERE name = ?',
                    [$title]
                );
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
     * Reading by id returns the response with its status, subject, questionnaire and answer.
     */
    public function testReadReturnsSeededResponse(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->idA);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededResponse(
            $this->decodeJson($response),
            $this->idA,
            $this->patientA,
            $this->questionnaireA
        );
    }

    /**
     * An _id search returns only the response it names.
     */
    public function testSearchByIdReturnsOnlyThatResponse(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->idA])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededResponse($resources[0], $this->idA, $this->patientA, $this->questionnaireA);
    }

    /**
     * A patient search finds that patient's response and not the other patient's.
     */
    public function testSearchByPatientFindsOnlyThatPatientsResponse(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['patient' => $this->patientA])
        );
        $ids = $this->bundleIds($bundle);
        $this->assertContains($this->idA, $ids);
        $this->assertNotContains($this->idB, $ids, 'A patient search must not return another patient\'s response');
    }

    /**
     * A questionnaire search finds the response to that questionnaire and not the other one.
     */
    public function testSearchByQuestionnaireFindsOnlyMatchingResponse(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['questionnaire' => 'Questionnaire/' . $this->questionnaireB])
        );
        $ids = $this->bundleIds($bundle);
        $this->assertContains($this->idB, $ids);
        $this->assertNotContains($this->idA, $ids, 'A questionnaire search must not return a response to another');
    }

    /**
     * A search with no parameters includes both seeded responses.
     */
    public function testSearchWithoutParametersIncludesSeededResponses(): void
    {
        $bundle = $this->assertCollectionBundle($this->testClient->get(self::ENDPOINT));
        $ids = $this->bundleIds($bundle);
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
     * Reading an absent id returns 404 with {"error": "Not Found"}, not a FHIR OperationOutcome.
     */
    public function testReadAbsentIdReturnsNotFound(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, self::ABSENT_ID);
        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame(['error' => 'Not Found'], $this->decodeJson($response));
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
     * Returns the uuid of the patient fixture at the given position.
     *
     * @param array<array-key, mixed> $patients
     */
    private function patientUuid(array $patients, int $position): string
    {
        $fixture = $patients[$position] ?? null;
        $this->assertIsArray($fixture);
        $record = QueryUtils::querySingleRow(
            'SELECT uuid FROM patient_data WHERE pubpid = ?',
            [$fixture['pubpid']]
        );
        $this->assertIsArray($record);
        return UuidRegistry::uuidToString($record['uuid']);
    }

    /**
     * Installs a questionnaire under the given title and returns its uuid.
     */
    private function installQuestionnaire(string $title): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/questionnaire.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $questionnaire = $fixtures[0];
        $this->assertIsArray($questionnaire);
        $questionnaire['title'] = $title;
        unset($questionnaire['id'], $questionnaire['url']);

        $rowId = (new QuestionnaireService())->saveQuestionnaireResource($questionnaire);
        $this->assertNotEmpty($rowId);
        $binUuid = QueryUtils::fetchSingleValue(
            'SELECT uuid FROM questionnaire_repository WHERE id = ?',
            'uuid',
            [$rowId]
        );
        return UuidRegistry::uuidToString($binUuid);
    }

    /**
     * POSTs the response fixture for the given questionnaire and patient and returns its id.
     */
    private function seedResponse(string $questionnaireUuid, string $patientUuid): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/questionnaire-response.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['questionnaire'] = 'Questionnaire/' . $questionnaireUuid;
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
            'Seeding the response should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $id = $created['uuid'] ?? null;
        $this->assertIsString($id);
        return $id;
    }

    /**
     * Asserts a seeded response: type, id, status, subject, questionnaire, authored and the answer.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededResponse(
        array $resource,
        string $id,
        string $patientUuid,
        string $questionnaireUuid
    ): void {
        $this->assertSame('QuestionnaireResponse', $resource['resourceType'] ?? null);
        $this->assertSame($id, $resource['id'] ?? null);
        $this->assertSame('completed', $resource['status'] ?? null);
        $this->assertNotEmpty($resource['authored'] ?? null);

        $subject = $resource['subject'] ?? null;
        $this->assertIsArray($subject);
        $this->assertSame('Patient/' . $patientUuid, $subject['reference'] ?? null);

        $questionnaire = $resource['questionnaire'] ?? null;
        $this->assertIsString($questionnaire);
        $this->assertStringContainsString($questionnaireUuid, $questionnaire);

        $items = $resource['item'] ?? null;
        $this->assertIsArray($items);
        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertIsArray($item);
        $this->assertSame('1', $item['linkId'] ?? null);
        $answers = $item['answer'] ?? null;
        $this->assertIsArray($answers);
        $answer = $answers[0] ?? null;
        $this->assertIsArray($answer);
        $this->assertSame(self::ANSWER, $answer['valueString'] ?? null);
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
     * Returns the id of each QuestionnaireResponse in a Bundle.
     *
     * @param array<array-key, mixed> $bundle
     * @return list<string>
     */
    private function bundleIds(array $bundle): array
    {
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            if (($resource['resourceType'] ?? null) !== 'QuestionnaireResponse') {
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
