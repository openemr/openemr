<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs\PatientTabs;

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Tabs\PatientTabs\PatientTabLimitResponse;
use OpenEMR\Tabs\PatientTabs\PatientTabsEndpoint;
use OpenEMR\Tabs\PatientTabs\PatientTabService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
class PatientTabsEndpointTest extends TestCase
{
    private const MAX = 2;

    private SessionWrapperFactory $factory;
    private ?SessionInterface $savedSession = null;
    private Session $session;
    private int $nextId = 0;
    /** @var list<list<int>> */
    private array $lookups = [];
    /** @var list<int> patients the user may not view */
    private array $hidden = [];

    protected function setUp(): void
    {
        $this->factory = SessionWrapperFactory::getInstance();
        $active = (new \ReflectionClass($this->factory))->getProperty('activeSession')->getValue($this->factory);
        $this->savedSession = $active instanceof SessionInterface ? $active : null;
        $this->session = new Session(new MockArraySessionStorage());
        $this->factory->setActiveSession($this->session);
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass($this->factory))->getProperty('activeSession')->setValue($this->factory, $this->savedSession);
    }

    /**
     * @param array<string, string> $fields
     * @return array{int, array<string, mixed>, JsonResponse}
     */
    private function post(array $fields): array
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@1000');
            }
        };
        $service = new PatientTabService($clock, self::MAX, fn(): string => 'tab' . ++$this->nextId, fn(int $pid): bool => !in_array($pid, $this->hidden, true), static fn(int $encounter): ?int => null);
        $response = (new PatientTabsEndpoint($service, self::MAX, $this->lookUp(...)))->respond(Request::create('/x', 'POST', $fields), $this->session);
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        /** @var array<string, mixed> $body */
        return [$response->getStatusCode(), $body, $response];
    }

    /**
     * A stand-in for PatientTabsEndpoint::peopleFromDatabase().
     *
     * @param list<int> $pids
     * @return array<int, array<string, string>>
     */
    private function lookUp(array $pids): array
    {
        $this->lookups[] = $pids;
        $found = [];
        foreach ($pids as $pid) {
            $found[$pid] = ['fname' => 'First' . $pid, 'lname' => 'Last' . $pid, 'DOB' => '1970-01-01', 'sex' => 'Female', 'pubpid' => 'P' . $pid];
        }
        return $found;
    }

    public function testOpenAnswersTheTabsWithTheirPatients(): void
    {
        [$status, $body] = $this->post(['action' => 'open', 'pid' => '10']);

        self::assertSame(200, $status);
        self::assertSame('tab1', $body['active']);
        self::assertSame(self::MAX, $body['max']);
        self::assertSame(
            [['id' => 'tab1', 'pid' => 10, 'encounter' => 0, 'lastUsed' => 1000, 'fname' => 'First10', 'lname' => 'Last10', 'dob' => '1970-01-01', 'sex' => 'Female', 'pubpid' => 'P10']],
            $body['tabs'],
        );
    }

    public function testAPatientTheUserMayNotViewIsNotOpenedOrDescribed(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->hidden = [20];
        $before = $this->session->all();
        $this->lookups = [];

        [$status, $body] = $this->post(['action' => 'open', 'pid' => '20']);

        self::assertSame(403, $status);
        self::assertSame(['error' => 'forbidden'], $body);
        self::assertSame($before, $this->session->all());
        self::assertSame([], $this->lookups, 'Nothing about any patient should be looked up');
    }

    public function testSwitchingToAPatientTheUserMayNoLongerViewIsRefused(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->post(['action' => 'open', 'pid' => '20']);
        $this->hidden = [10];

        [$status, $body] = $this->post(['action' => 'activate', 'tab' => 'tab1']);

        self::assertSame(403, $status);
        self::assertSame(['error' => 'forbidden'], $body);
        self::assertSame(20, $this->session->get('pid'));
    }

    public function testOneOverTheMaxIsAConflictThatNamesTheMax(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->post(['action' => 'open', 'pid' => '20']);

        [$status, $body, $response] = $this->post(['action' => 'open', 'pid' => '30']);

        self::assertSame(409, $status);
        self::assertSame('limit', $body['error']);
        self::assertSame((string) self::MAX, $response->headers->get(PatientTabLimitResponse::HEADER));
        self::assertIsArray($body['tabs']);
        self::assertCount(2, $body['tabs']);
    }

    public function testSwitchingAndClosing(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->post(['action' => 'open', 'pid' => '20']);

        [, $switched] = $this->post(['action' => 'activate', 'tab' => 'tab1']);
        self::assertSame('tab1', $switched['active']);

        [, $closed] = $this->post(['action' => 'close', 'tab' => 'tab1']);
        self::assertNull($closed['active']);
        self::assertIsArray($closed['tabs']);
        self::assertCount(1, $closed['tabs']);
    }

    public function testShowingNoPatientKeepsThePatientsListed(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->post(['action' => 'open', 'pid' => '20']);

        [$status, $body] = $this->post(['action' => 'show_none']);

        self::assertSame(JsonResponse::HTTP_OK, $status);
        self::assertNull($body['active']);
        self::assertIsArray($body['tabs']);
        self::assertCount(2, $body['tabs']);
        self::assertTrue(PatientTabsEndpoint::needsPatientAccess(Request::create('/x', 'POST', ['action' => 'show_none'])));
    }

    public function testSwitchingToATabThatIsGoneIsNotFound(): void
    {
        [$status, $body] = $this->post(['action' => 'activate', 'tab' => 'gone']);

        self::assertSame(404, $status);
        self::assertSame('unknown_tab', $body['error']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badRequestProvider(): array
    {
        return [
            'no pid' => [['action' => 'open']],
            'pid zero' => [['action' => 'open', 'pid' => '0']],
            'pid not a number' => [['action' => 'open', 'pid' => '1x']],
            'negative pid' => [['action' => 'open', 'pid' => '-3']],
            'no window' => [['action' => 'claim_window']],
            'window too long' => [['action' => 'claim_window', 'window' => str_repeat('w', 65)]],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('badRequestProvider')]
    public function testBadRequests(array $fields): void
    {
        [$status, $body] = $this->post($fields);

        self::assertSame(400, $status);
        self::assertSame(['error' => 'bad_request'], $body);
    }

    public function testClaimingTheWindow(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $this->lookups = [];

        [$status, $body] = $this->post(['action' => 'claim_window', 'window' => 'w1']);

        self::assertSame(200, $status);
        self::assertSame('w1', $this->session->get(PatientTabService::WINDOW_SESSION_KEY));
        // Every login claims its window, patient access or not: the answer names no patients.
        self::assertSame(['claimed' => true], $body);
        self::assertSame([], $this->lookups);
    }

    public function testListingWithNoPatientOpenLooksNobodyUp(): void
    {
        [$status, $body] = $this->post(['action' => 'list']);

        self::assertSame(200, $status);
        self::assertSame(['active' => null, 'max' => self::MAX, 'tabs' => []], $body);
        self::assertSame([], $this->lookups);
    }

    public function testAPatientWhoCannotBeFoundStillHasATab(): void
    {
        $this->post(['action' => 'open', 'pid' => '10']);
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@1000');
            }
        };
        $endpoint = new PatientTabsEndpoint(new PatientTabService($clock, self::MAX, fn(): string => 'x', static fn(int $pid): bool => true, static fn(int $encounter): ?int => null), self::MAX, static fn(array $pids): array => []);

        $body = json_decode((string) $endpoint->respond(Request::create('/x', 'POST', ['action' => 'list']), $this->session)->getContent(), true);

        self::assertIsArray($body);
        self::assertSame([['id' => 'tab1', 'pid' => 10, 'encounter' => 0, 'lastUsed' => 1000, 'fname' => '', 'lname' => '', 'dob' => '', 'sex' => '', 'pubpid' => '']], $body['tabs']);
    }

    public function testOnlyClaimingTheWindowSkipsThePatientAccessCheck(): void
    {
        self::assertFalse(PatientTabsEndpoint::needsPatientAccess(Request::create('/x', 'POST', ['action' => 'claim_window'])));
        foreach (['open', 'activate', 'close', 'list', ''] as $action) {
            self::assertTrue(PatientTabsEndpoint::needsPatientAccess(Request::create('/x', 'POST', ['action' => $action])), $action);
        }
        // The action is read from the posted fields only, as respond() reads it.
        self::assertTrue(PatientTabsEndpoint::needsPatientAccess(Request::create('/x?action=claim_window', 'POST')));
    }
}
