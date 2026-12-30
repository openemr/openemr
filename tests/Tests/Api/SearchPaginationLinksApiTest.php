<?php

/**
 * Search Pagination Link API Tests
 *
 * Follows the links that the standard API search endpoints return, as a client
 * would, and checks that the pages hold every record exactly once.
 *
 * Runs in the api test suite (requires a running OpenEMR instance; set
 * OPENEMR_BASE_URL_API when the instance is not at https://localhost).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SearchPaginationLinksApiTest extends TestCase
{
    private const RECORD_COUNT = 5;
    private const PATIENT_COUNT = 300;
    private const PATIENT_MATCH_COUNT = 60;

    private ApiTestClient $client;
    private FixtureManager $fixtureManager;
    private int $pid;
    private string $puuid;
    private string $namePrefix;

    protected function setUp(): void
    {
        $baseUrl = getenv("OPENEMR_BASE_URL_API", true) ?: "https://localhost";
        $this->client = new ApiTestClient($baseUrl, false);
        $this->client->setAuthTokenOrFail(ApiTestClient::OPENEMR_AUTH_ENDPOINT);
        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();

        $patient = QueryUtils::querySingleRow(
            "SELECT `pid`, `uuid` FROM `patient_data` WHERE `pubpid` LIKE ? ORDER BY `pid` LIMIT 1",
            [FixtureManager::PATIENT_FIXTURE_PUBPID_PREFIX . "%"]
        );
        $this->assertIsArray($patient);
        $this->assertIsNumeric($patient['pid']);
        $this->assertIsString($patient['uuid']);
        $this->pid = (int) $patient['pid'];
        $this->puuid = UuidRegistry::uuidToString($patient['uuid']);
        // unique per run so searches only match rows this test created
        $this->namePrefix = "test-fixture-ApiPaging-" . uniqid();
    }

    protected function tearDown(): void
    {
        try {
            UuidRegistryCleanup::sweepRowsAndUuidEntries('insurance_companies', 'name LIKE ?', [$this->namePrefix . '%']);
            UuidRegistryCleanup::sweepRowsAndUuidEntries('employer_data', 'name LIKE ?', [$this->namePrefix . '%']);
            UuidRegistryCleanup::sweepRowsAndUuidEntries('insurance_data', 'plan_name LIKE ?', [$this->namePrefix . '%']);
            UuidRegistryCleanup::sweepRowsAndUuidEntries('patient_data', 'pubpid LIKE ?', [$this->namePrefix . '%']);
            $this->fixtureManager->removePatientFixtures();
            $this->client->cleanupRevokeAuth();
        } finally {
            $this->client->cleanupClient();
        }
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endpointProvider(): array
    {
        return [
            'insurance company' => ['insurance_company'],
            'employer' => ['employer'],
            'patient insurance' => ['insurance'],
        ];
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function testNextLinksReachEveryRecordOnce(string $resource): void
    {
        [$endpoint, $filter] = $this->seed($resource);
        $everyUuid = $this->uuids($this->fetch($endpoint, $filter));
        $this->assertCount(self::RECORD_COUNT, $everyUuid);

        $page = $this->fetch($endpoint, [...$filter, '_limit' => '2']);
        $pages = [$this->uuids($page)];
        while (isset($page['links']['next'])) {
            $this->assertLessThan(self::RECORD_COUNT, count($pages), 'the next links must end');
            $page = $this->follow($page['links']['next']);
            $pages[] = $this->uuids($page);
        }

        $this->assertSame([2, 2, 1], array_map(count(...), $pages));
        $this->assertSame($everyUuid, array_merge(...$pages));
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function testFirstAndPreviousLinksReturnToTheFirstPage(string $resource): void
    {
        [$endpoint, $filter] = $this->seed($resource);
        $first = $this->fetch($endpoint, [...$filter, '_limit' => '2']);
        $this->assertArrayNotHasKey('previous', $first['links']);
        $second = $this->fetch($endpoint, [...$filter, '_limit' => '2', '_offset' => '2']);

        $this->assertNotSame($this->uuids($first), $this->uuids($second));
        $this->assertSame($this->uuids($first), $this->uuids($this->follow($second['links']['first'])));
        $this->assertSame($this->uuids($first), $this->uuids($this->follow($second['links']['previous'] ?? '')));
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function testFirstLinkOfAnUnpagedSearchReturnsEveryRecord(string $resource): void
    {
        [$endpoint, $filter] = $this->seed($resource);
        $unpaged = $this->fetch($endpoint, $filter);

        $this->assertCount(self::RECORD_COUNT, $unpaged['data']);
        $this->assertArrayNotHasKey('next', $unpaged['links']);
        $this->assertSame($this->uuids($unpaged), $this->uuids($this->follow($unpaged['links']['first'])));
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function testOffsetWithoutAPageSizeSkipsRecords(string $resource): void
    {
        [$endpoint, $filter] = $this->seed($resource);
        $everyUuid = $this->uuids($this->fetch($endpoint, $filter));

        $this->assertSame(array_slice($everyUuid, 2), $this->uuids($this->fetch($endpoint, [...$filter, '_offset' => '2'])));
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function testUnsupportedAndInvalidParametersAreStillRejected(string $resource): void
    {
        [$endpoint] = $this->seed($resource);
        foreach ([['_limit' => '2', 'not_a_field' => '1'], ['_offset' => '-1'], ['_count' => '-1']] as $params) {
            $response = $this->client->get($endpoint, $params);
            $this->assertSame(400, $response->getStatusCode(), http_build_query($params));
        }
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patientSortProvider(): array
    {
        return [
            'no sort' => [[]],
            'sort by a value the patients share' => [['_sort' => 'lname']],
        ];
    }

    /**
     * @param array<string, string> $sort
     */
    #[Test]
    #[DataProvider('patientSortProvider')]
    public function testPatientNextLinksReachEveryMatchOnce(array $sort): void
    {
        $expected = $this->seedPatients();
        $page = $this->fetch('/apis/default/api/patient', ['lname' => $this->namePrefix, ...$sort, '_count' => '10']);
        $returned = $this->uuids($page);
        while (isset($page['links']['next'])) {
            $this->assertLessThan(self::PATIENT_MATCH_COUNT, count($returned), 'the next links must end');
            $page = $this->follow($page['links']['next']);
            $returned = [...$returned, ...$this->uuids($page)];
        }

        sort($expected);
        sort($returned);
        $this->assertSame($expected, $returned);
    }

    #[Test]
    public function testPatientNextLinkKeepsThePageSize(): void
    {
        $page = $this->fetch('/apis/default/api/patient', ['_limit' => '1']);
        $this->assertCount(1, $page['data']);
        $next = $this->follow($page['links']['next'] ?? '');

        $this->assertCount(1, $next['data']);
        $this->assertNotSame($this->uuids($page), $this->uuids($next));
    }

    #[Test]
    public function testPatientOffsetWithoutAPageSizeSkipsRecords(): void
    {
        $everyUuid = $this->uuids($this->fetch('/apis/default/api/patient', []));
        $this->assertGreaterThan(1, count($everyUuid));

        $this->assertCount(count($everyUuid) - 1, $this->uuids($this->fetch('/apis/default/api/patient', ['_offset' => '1'])));
    }

    #[Test]
    public function testPatientPageWithoutRecordsKeepsThePageSize(): void
    {
        foreach ([['_offset' => '1000000'], ['fname' => 'test-fixture-ApiPaging-nobody']] as $params) {
            $body = $this->fetch('/apis/default/api/patient', [...$params, '_count' => '1']);

            $this->assertSame([], $this->uuids($body));
            $this->assertStringEndsWith('&_offset=0&_count=1', $body['links']['first']);
        }
    }

    #[Test]
    public function testPatientSearchRejectsAnInvalidPage(): void
    {
        foreach ([['_count' => '-1'], ['_limit' => '-1'], ['_offset' => '-1'], ['_count' => 'abc'], ['_limit' => '1', '_count' => 'abc'], ['_count' => '1', '_offset' => (string) PHP_INT_MAX]] as $params) {
            $response = $this->client->get('/apis/default/api/patient', $params);
            $this->assertSame(400, $response->getStatusCode(), http_build_query($params));
        }
    }

    /**
     * @return array{string, array<string, string>} the endpoint, and the search that matches only the seeded rows
     */
    private function seed(string $resource): array
    {
        for ($i = 1; $i <= self::RECORD_COUNT; $i++) {
            $name = $this->namePrefix . ' ' . $i;
            match ($resource) {
                'insurance_company' => $this->insertRow('insurance_companies', ['id' => QueryUtils::generateId(), 'name' => $name]),
                'employer' => $this->insertRow('employer_data', ['pid' => $this->pid, 'name' => $name, 'date' => '2024-01-01 00:00:00']),
                'insurance' => $this->insertRow('insurance_data', [
                    'pid' => $this->pid,
                    'type' => 'primary',
                    'plan_name' => $name,
                    'date' => "2024-01-0$i",
                    'date_end' => "2024-01-0$i",
                ]),
                default => self::fail("unknown resource $resource"),
            };
        }
        return match ($resource) {
            'insurance_company' => ['/apis/default/api/insurance_company', ['name' => $this->namePrefix]],
            'employer' => ["/apis/default/api/patient/{$this->puuid}/employer", ['name' => $this->namePrefix]],
            default => ["/apis/default/api/patient/{$this->puuid}/insurance", ['plan_name' => $this->namePrefix]],
        };
    }

    /**
     * Adds patients whose uuid order differs from the order they were added in. Without that,
     * an unsorted search can return every match even when its order is not fixed.
     *
     * @return list<string> the uuids of the patients whose last name is the name prefix
     */
    private function seedPatients(): array
    {
        $lastPid = QueryUtils::fetchSingleValue('SELECT MAX(`pid`) AS `pid` FROM `patient_data`', 'pid');
        $this->assertIsNumeric($lastPid);

        $registry = new UuidRegistry(['table_name' => 'patient_data']);
        $uuids = [];
        for ($i = 0; $i < self::PATIENT_COUNT; $i++) {
            $uuids[] = $registry->createUuid();
        }
        sort($uuids);

        $matches = [];
        foreach (array_keys($uuids) as $i) {
            // 37 shares no factor with the number of patients, so each uuid is used once
            $uuid = $uuids[$i * 37 % self::PATIENT_COUNT];
            $isMatch = $i % intdiv(self::PATIENT_COUNT, self::PATIENT_MATCH_COUNT) === 0;
            $this->insertRow('patient_data', [
                'uuid' => $uuid,
                'pid' => (int) $lastPid + 1 + $i,
                'pubpid' => $this->namePrefix . ' ' . $i,
                'lname' => $isMatch ? $this->namePrefix : 'no match',
            ]);
            if ($isMatch) {
                $matches[] = UuidRegistry::uuidToString($uuid);
            }
        }
        return $matches;
    }

    /**
     * @param array<string, int|string> $row
     */
    private function insertRow(string $table, array $row): void
    {
        $row['uuid'] ??= (new UuidRegistry(['table_name' => $table]))->createUuid();
        $columns = implode(', ', array_map(static fn(string $column): string => "`$column`", array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        QueryUtils::sqlStatementThrowException("INSERT INTO `$table` ($columns) VALUES ($marks)", array_values($row));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: list<array{uuid: string}>, links: array{first: string, previous?: string, next?: string}}
     */
    private function fetch(string $endpoint, array $params): array
    {
        $response = $this->client->get($endpoint, $params);
        $this->assertSame(200, $response->getStatusCode(), $endpoint . '?' . http_build_query($params) . ' returned ' . $response->getBody());
        $body = Json::decode((string) $response->getBody());
        $this->assertIsArray($body);

        $records = $body['data'] ?? null;
        $this->assertIsArray($records);
        $data = [];
        foreach ($records as $record) {
            $this->assertIsArray($record);
            $uuid = $record['uuid'] ?? null;
            $this->assertIsString($uuid);
            $data[] = ['uuid' => $uuid];
        }

        $bodyLinks = $body['links'] ?? null;
        $this->assertIsArray($bodyLinks);
        $first = $bodyLinks['first'] ?? null;
        $this->assertIsString($first);
        $links = ['first' => $first];
        foreach (['previous', 'next'] as $name) {
            if (array_key_exists($name, $bodyLinks)) {
                $link = $bodyLinks[$name];
                $this->assertIsString($link);
                $links[$name] = $link;
            }
        }
        return ['data' => $data, 'links' => $links];
    }

    /**
     * @return array{data: list<array{uuid: string}>, links: array{first: string, previous?: string, next?: string}}
     */
    private function follow(string $link): array
    {
        $path = parse_url($link, PHP_URL_PATH);
        $this->assertIsString($path, "not a link: '$link'");
        parse_str((string) parse_url($link, PHP_URL_QUERY), $params);
        return $this->fetch($path, array_filter($params, is_string(...), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param array{data: list<array{uuid: string}>, ...} $body
     * @return list<string>
     */
    private function uuids(array $body): array
    {
        return array_column($body['data'], 'uuid');
    }
}
