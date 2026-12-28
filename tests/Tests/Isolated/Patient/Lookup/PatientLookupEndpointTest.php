<?php

/**
 * Isolated tests for the answer to a live patient search.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Lookup;

use OpenEMR\Patient\Lookup\PatientLookup;
use OpenEMR\Patient\Lookup\PatientLookupEndpoint;
use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class PatientLookupEndpointTest extends TestCase
{
    /** @var list<array{string, array<int, string|int>}> */
    private array $queries = [];

    #[Test]
    public function aSearchIsAnsweredWithItsPatients(): void
    {
        $response = $this->endpoint([[[
            'pid' => 7, 'lname' => 'Smith', 'fname' => 'Jo', 'mname' => '', 'DOB' => '1980-03-14',
            'phone_cell' => '555-444-3333', 'phone_home' => '', 'phone_biz' => '', 'pubpid' => 'P7',
            'lookup_deceased' => 0, PatientFinderQueryBuilder::ACTIVE_ALIAS => 1,
        ]]])->respond(self::post(['term' => ' smi ']));

        $this->assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        $this->assertSame([
            'patients' => [[
                'pid' => 7,
                'externalId' => 'P7',
                'lname' => 'Smith',
                'fname' => 'Jo',
                'name' => 'Smith, Jo',
                'dob' => '1980-03-14',
                'dobText' => '03/14/1980',
                'phone' => '555-444-3333',
                'inactive' => false,
                'deceased' => false,
            ]],
            'more' => false,
            'incomplete' => false,
        ], self::body($response));
        $this->assertContains('smi%', $this->queries[0][1]);
    }

    #[Test]
    public function anSsnSearchSearchesTheSsn(): void
    {
        $this->endpoint([[]])->respond(self::post(['term' => '6789', 'by' => 'ssn']));

        $this->assertCount(1, $this->queries);
        $this->assertStringContainsString('patient_data.ss', $this->queries[0][0]);
        $this->assertContains('%6789', $this->queries[0][1]);
    }

    #[Test]
    public function aBlankTermFindsNoOne(): void
    {
        $response = $this->endpoint([])->respond(self::post(['term' => '  ']));

        $this->assertSame(['patients' => [], 'more' => false, 'incomplete' => false], self::body($response));
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function aShortSsnIsAnsweredIncompleteNotEmpty(): void
    {
        $response = $this->endpoint([])->respond(self::post(['term' => '678', 'by' => 'ssn']));

        $this->assertSame(['patients' => [], 'more' => false, 'incomplete' => true], self::body($response));
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function onlyAPostIsAnswered(): void
    {
        $request = Request::create('/', 'GET', ['patient_lookup' => '1', 'term' => 'smi', 'csrf_token_form' => 'good']);

        $response = $this->endpoint([])->respond($request);

        $this->assertSame(JsonResponse::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function aWrongOrMissingTokenIsRefused(): void
    {
        $wrong = $this->endpoint([])->respond(self::post(['term' => 'smi', 'csrf_token_form' => 'bad']));
        $missing = $this->endpoint([])->respond(Request::create('/', 'POST', ['patient_lookup' => '1', 'term' => 'smi']));

        $this->assertSame(JsonResponse::HTTP_FORBIDDEN, $wrong->getStatusCode());
        $this->assertSame('csrf', self::body($wrong)['reason']);
        $this->assertSame(JsonResponse::HTTP_FORBIDDEN, $missing->getStatusCode());
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function aTermThatIsNotTextIsRefused(): void
    {
        $response = $this->endpoint([])->respond(self::post(['term' => ['smi']]));

        $this->assertSame(JsonResponse::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function aTermShorterThanTheSiteMinimumIsIncompleteAndNotSearched(): void
    {
        $response = $this->endpoint([], 3)->respond(self::post(['term' => ' sm ']));

        $this->assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['patients' => [], 'more' => false, 'incomplete' => true], self::body($response));
        $this->assertSame([], $this->queries);
    }

    #[Test]
    public function aTermAsLongAsTheSiteMinimumIsSearched(): void
    {
        $this->endpoint([], 3)->respond(self::post(['term' => 'smi']));

        $this->assertNotSame([], $this->queries);
    }

    /**
     * @param list<list<array<string, mixed>>> $answers the rows each search returns, in turn
     */
    private function endpoint(array $answers, int $minLength = 1): PatientLookupEndpoint
    {
        $lookup = new PatientLookup(
            new EventDispatcher(),
            new PatientFinderQueryBuilder(
                static fn(string $column, array $tables): string => '`' . $column . '`',
                static fn(string $date): string => $date,
            ),
            PatientLookupRestriction::none(),
            function (string $sql, array $binds) use (&$answers): array {
                $this->queries[] = [$sql, $binds];
                return array_shift($answers) ?? [];
            },
        );
        return new PatientLookupEndpoint(
            $lookup,
            static fn(string $token): bool => $token === 'good',
            static fn(string $date): string => substr($date, 5, 2) . '/' . substr($date, 8, 2) . '/' . substr($date, 0, 4),
            $minLength,
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function post(array $fields): Request
    {
        return Request::create('/', 'POST', $fields + ['patient_lookup' => '1', 'csrf_token_form' => 'good']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(JsonResponse $response): array
    {
        $content = $response->getContent();
        self::assertIsString($content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        /** @var array<string, mixed> $body */
        return $body;
    }
}
