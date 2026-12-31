<?php

/**
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Session\SessionConfiguration;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Session\Storage\ReadAndCloseNativeSessionStorage;
use OpenEMR\Common\Session\WriteThroughSession;
use OpenEMR\RestControllers\BackgroundServiceRestController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

#[Group('isolated')]
#[Group('background-services')]
final class BackgroundServiceRestControllerTest extends TestCase
{
    public function testLocalRunReleasesBeforeWorkAndLateReadsDoNotRestoreOldState(): void
    {
        $request = new HttpRestRequest();
        $request->setIsLocalApi(true);
        $options = new SessionConfiguration(name: 'BackgroundTest', cookiePath: '/');
        $storage = new ReadAndCloseNativeSessionStorage($options);
        $session = new WriteThroughSession($storage);
        $session->start();
        $session->set('test_marker', 'before');
        $id = $session->getId();
        $request->setSession($session);
        try {
            $factory = new SessionWrapperFactory(webRoot: '');
            $factory->setActiveSession($session, $storage);
            $runner = new BackgroundServiceRunnerFixture([]);
            (new BackgroundServiceRestController(runner: $runner, sessionFactory: $factory))->runAllDue($request);
            $this->assertSame(PHP_SESSION_NONE, $runner->sessionStatus);
            $this->assertFalse($runner->lastForce);
            $this->assertNull($runner->lastServiceName);

            // Another request updates this session during background work.
            $next = new WriteThroughSession(new ReadAndCloseNativeSessionStorage($options));
            $next->setId($id);
            $next->start();
            $this->assertSame('before', $next->get('test_marker'));
            $next->set('test_marker', 'newer');
            $next->save();

            // A translator or telemetry subscriber may still read at termination.
            $this->assertSame('before', $session->get('test_marker'));
            $session->save();
            $this->assertSame(PHP_SESSION_NONE, session_status());
            $next->start();
            $this->assertSame('newer', $next->get('test_marker'));
            $next->save();
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }
    }

    public function testExternalRunDoesNotReleaseTheRequestSession(): void
    {
        $request = new HttpRestRequest();
        $storage = new ReadAndCloseNativeSessionStorage(new SessionConfiguration(name: 'ExternalTest', cookiePath: '/'));
        $session = new WriteThroughSession($storage);
        $session->start();
        $request->setSession($session);
        try {
            $factory = new SessionWrapperFactory(webRoot: '');
            $factory->setActiveSession($session, $storage);
            $runner = new BackgroundServiceRunnerFixture([]);
            (new BackgroundServiceRestController(runner: $runner, sessionFactory: $factory))->runAllDue($request);
            $this->assertSame(PHP_SESSION_ACTIVE, $runner->sessionStatus);
        } finally {
            $session->save();
        }
    }

    public function testLocalRunDoesNotReleaseStorageForADifferentActiveSession(): void
    {
        $request = new HttpRestRequest();
        $request->setIsLocalApi(true);
        $options = new SessionConfiguration(name: 'OtherSessionTest', cookiePath: '/');
        $storage = new ReadAndCloseNativeSessionStorage($options);
        $session = new WriteThroughSession($storage);
        $session->start();
        $request->setSession($session);
        try {
            $factory = new SessionWrapperFactory(webRoot: '');
            $otherSession = new WriteThroughSession(new ReadAndCloseNativeSessionStorage($options));
            $factory->setActiveSession($otherSession, $storage);
            $runner = new BackgroundServiceRunnerFixture([]);
            (new BackgroundServiceRestController(runner: $runner, sessionFactory: $factory))->runAllDue($request);
            $this->assertSame(PHP_SESSION_ACTIVE, $runner->sessionStatus);
        } finally {
            $session->save();
        }
    }

    public function testRunAllDueReturnsResultsArray(): void
    {
        $results = [
            ['name' => 'phimail', 'status' => 'executed'],
            ['name' => 'Email_Service', 'status' => 'not_due'],
        ];
        $runner = new BackgroundServiceRunnerFixture($results);
        $controller = new BackgroundServiceRestController(runner: $runner);

        $response = $controller->runAllDue();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['results' => $results], $this->decodeJsonBody($response));
        // Lock the runAllDue() contract: it must advance only services that
        // are due (name=null) and must never bypass intervals (force=false).
        // ACL-gating was deliberately skipped at the route level on the
        // understanding that the endpoint's effect is bounded to cron-equivalent
        // behavior; a regression here would break that guarantee.
        $this->assertNull($runner->lastServiceName);
        $this->assertFalse($runner->lastForce);
    }

    /** A named service that deferred its work did not run: the endpoint's non-execution answer, 409. */
    public function testRunServiceAnswersConflictForADeferredService(): void
    {
        $controller = new BackgroundServiceRestController(
            runner: new BackgroundServiceRunnerFixture([['name' => 'Task_Sweep', 'status' => 'deferred']]),
        );

        $response = $controller->runService('Task_Sweep');

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['service' => 'Task_Sweep', 'status' => 'deferred'], $this->decodeJsonBody($response));
    }

    public function testRunAllDueReturnsEmptyResultsWhenNothingDue(): void
    {
        // Returning HTTP 200 with an empty results array (rather than 204 or
        // an error) is the contract: the runner is always correct to invoke,
        // and "no services were due" is a successful no-op.
        $controller = new BackgroundServiceRestController(
            runner: new BackgroundServiceRunnerFixture([]),
        );

        $response = $controller->runAllDue();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['results' => []], $this->decodeJsonBody($response));
    }

    public function testRunAllDueReturnsHttp200EvenWhenServicesErrored(): void
    {
        // Per-service errors do not fail the request. The caller inspects
        // individual statuses; this mirrors how cron would continue to
        // advance remaining services after one misbehaves.
        $results = [
            ['name' => 'phimail', 'status' => 'executed'],
            ['name' => 'Email_Service', 'status' => 'error'],
        ];
        $controller = new BackgroundServiceRestController(
            runner: new BackgroundServiceRunnerFixture($results),
        );

        $response = $controller->runAllDue();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['results' => $results], $this->decodeJsonBody($response));
    }

    /**
     * @return array<mixed>
     */
    private function decodeJsonBody(Response $response): array
    {
        $body = $response->getContent();
        $this->assertIsString($body);
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        return $decoded;
    }
}
