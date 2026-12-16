<?php

/**
 * HTTP search and read tests for the FHIR Questionnaire resource.
 *
 * QuestionnaireFhirWriteApiTest covers POST and PUT; this covers GET /fhir/Questionnaire and
 * GET /fhir/Questionnaire/:uuid. Two questionnaires are seeded through the API in setUp, each
 * with its own title and code, so the search tests can check that a search finds the one it
 * names and leaves the other out.
 *
 * The repository keys a questionnaire by its title, so every title carries random bytes per run
 * and tearDown deletes this run's rows by exact title, never by a shared prefix.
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
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

final class QuestionnaireFhirApiTest extends TestCase
{
    private const ENDPOINT = '/apis/default/fhir/Questionnaire';
    private const ABSENT_ID = '11111111-1111-1111-1111-111111111111';
    private const TITLE_PREFIX = 'test-fixture Questionnaire read';
    private const CODE_SYSTEM = 'http://loinc.org';

    private ApiTestClient $testClient;
    private string $titleA;
    private string $titleB;
    private string $codeA;
    private string $codeB;
    private string $idA;
    private string $idB;

    /**
     * Seeds two questionnaires and gets an API token.
     */
    protected function setUp(): void
    {
        $this->testClient = new ApiTestClient(self::baseUrl(), false);
        $this->testClient->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);

        $suffix = bin2hex(random_bytes(4));
        $this->titleA = self::TITLE_PREFIX . ' A ' . $suffix;
        $this->titleB = self::TITLE_PREFIX . ' B ' . $suffix;
        $this->codeA = 'test-fixture-code-a-' . $suffix;
        $this->codeB = 'test-fixture-code-b-' . $suffix;
        $this->idA = $this->seedQuestionnaire($this->titleA, $this->codeA);
        $this->idB = $this->seedQuestionnaire($this->titleB, $this->codeB);
    }

    /**
     * Removes this run's questionnaires by exact title, then revokes the token.
     */
    protected function tearDown(): void
    {
        // tearDown() still runs when setUp() failed part way, so each title is checked first.
        // Exact titles, not the shared prefix: another worker running this suite keeps its rows.
        try {
            foreach ([$this->titleA ?? null, $this->titleB ?? null] as $title) {
                if ($title === null) {
                    continue;
                }
                // The save gives every new questionnaire a dashboard assignment; no key cascades it.
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM content_assignments WHERE resource_type = 'questionnaire' AND resource_id IN "
                    . '(SELECT id FROM questionnaire_repository WHERE name = ?)',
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
     * Reading by id returns the questionnaire with its title, status and items.
     */
    public function testReadReturnsSeededQuestionnaire(): void
    {
        $response = $this->testClient->getOne(self::ENDPOINT, $this->idA);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSeededQuestionnaire($this->decodeJson($response), $this->idA, $this->titleA);
    }

    /**
     * An _id search returns only the questionnaire it names.
     */
    public function testSearchByIdReturnsOnlyThatQuestionnaire(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['_id' => $this->idA])
        );
        $resources = $this->bundleResources($bundle);
        $this->assertCount(1, $resources);
        $this->assertSeededQuestionnaire($resources[0], $this->idA, $this->titleA);
    }

    /**
     * A title search finds the questionnaire with that title and not the other one.
     */
    public function testSearchByTitleFindsOnlyMatchingQuestionnaire(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['title' => $this->titleA])
        );
        $ids = $this->bundleIds($bundle);
        $this->assertContains($this->idA, $ids);
        $this->assertNotContains($this->idB, $ids, 'A title search must not return a different title');
    }

    /**
     * A questionnaire-code search finds the questionnaire with that code and not the other one.
     */
    public function testSearchByCodeFindsOnlyMatchingQuestionnaire(): void
    {
        $bundle = $this->assertCollectionBundle(
            $this->testClient->get(self::ENDPOINT, ['questionnaire-code' => $this->codeB])
        );
        $ids = $this->bundleIds($bundle);
        $this->assertContains($this->idB, $ids);
        $this->assertNotContains($this->idA, $ids, 'A code search must not return a different code');
    }

    /**
     * A search with no parameters includes both seeded questionnaires.
     */
    public function testSearchWithoutParametersIncludesSeededQuestionnaires(): void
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
     * Reading an absent id returns 404. Unlike the patient-compartment resources, which answer
     * with an empty JSON array, this route answers with {"error": "Not Found"}.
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
     * POSTs the questionnaire fixture under the given title and code and returns the id it was given.
     */
    private function seedQuestionnaire(string $title, string $code): string
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/FHIR/questionnaire.json'),
            true
        );
        $this->assertIsArray($fixtures);
        $fixture = $fixtures[0];
        $this->assertIsArray($fixture);
        $fixture['title'] = $title;
        $fixture['code'] = [['system' => self::CODE_SYSTEM, 'code' => $code, 'display' => $title]];
        unset($fixture['id'], $fixture['url']);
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
            'Seeding the questionnaire should return 201. Body: ' . $responseBody
        );
        $created = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($created);
        $id = $created['uuid'] ?? null;
        $this->assertIsString($id);
        return $id;
    }

    /**
     * Asserts a seeded questionnaire: type, id, title, status and the two items of the fixture.
     *
     * @param array<array-key, mixed> $resource
     */
    private function assertSeededQuestionnaire(array $resource, string $id, string $title): void
    {
        $this->assertSame('Questionnaire', $resource['resourceType'] ?? null);
        $this->assertSame($id, $resource['id'] ?? null);
        $this->assertSame($title, $resource['title'] ?? null);
        $this->assertSame('active', $resource['status'] ?? null);

        $items = $resource['item'] ?? null;
        $this->assertIsArray($items);
        $linkIds = [];
        foreach ($items as $item) {
            $this->assertIsArray($item);
            $linkIds[] = $item['linkId'] ?? null;
        }
        $this->assertSame(['1', '2'], $linkIds);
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
     * Returns the id of each Questionnaire in a Bundle.
     *
     * @param array<array-key, mixed> $bundle
     * @return list<string>
     */
    private function bundleIds(array $bundle): array
    {
        $ids = [];
        foreach ($this->bundleResources($bundle) as $resource) {
            if (($resource['resourceType'] ?? null) !== 'Questionnaire') {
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
