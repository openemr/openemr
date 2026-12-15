<?php

/**
 * Isolated tests for the run button UpgradeSignInPage shows once signed in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\UpgradeSignIn;

use OpenEMR\Common\Auth\UpgradeSignIn\UpgradeSignIn;
use OpenEMR\Common\Auth\UpgradeSignIn\UpgradeSignInPage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class UpgradeSignInPageTest extends TestCase
{
    private const RELEASE = '8.7.0/594/15';

    private const RUN_TEMPLATE = '{{ page }}|{{ siteId }}|{{ title }}|{{ expired ? "expired" : "fresh" }}|{{ csrfToken }}';

    private const BUSY_TEMPLATE = 'busy|{{ siteId }}';

    private FakeSignInChecks $checks;

    private Session $session;

    protected function setUp(): void
    {
        $this->checks = new FakeSignInChecks();
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
    }

    public function testASignedInGetShowsTheRunButton(): void
    {
        $this->signInAsAdministrator();

        $response = $this->page()->confirmRun(Request::create('/sql_patch.php'), $this->session, 'sql_patch.php', 'Database Patch');

        $this->assertSame(
            'sql_patch.php|default|Database Patch|fresh|' . $this->signIn()->runToken($this->session),
            $this->body($response),
        );
    }

    public function testTheSignInPostShowsTheRunButton(): void
    {
        $token = $this->signIn()->formToken($this->session);
        $request = Request::create('/sql_patch.php', 'POST', [
            'upgrade_sign_in' => '1',
            'csrf_token_form' => $token,
            'username' => 'admin',
            'password' => 'pass',
        ]);
        $page = $this->page();

        $this->assertNull($page->respond($request, $this->session, 'sql_patch.php', '8.6.0'));
        $this->assertStringContainsString('|fresh|', $this->body($page->confirmRun($request, $this->session, 'sql_patch.php', 'Database Patch')));
    }

    public function testTheRunButtonsPostRuns(): void
    {
        $this->signInAsAdministrator();
        $request = Request::create('/sql_patch.php', 'POST', [
            'upgrade_run' => '1',
            'csrf_token_form' => $this->signIn()->runToken($this->session),
        ]);

        $this->assertNull($this->page()->confirmRun($request, $this->session, 'sql_patch.php', 'Database Patch'));
    }

    public function testTheRunButtonsFieldsOnAGetDoNotRun(): void
    {
        $this->signInAsAdministrator();
        $request = Request::create('/sql_patch.php', 'GET', [
            'upgrade_run' => '1',
            'csrf_token_form' => $this->signIn()->runToken($this->session),
        ]);

        $this->assertInstanceOf(Response::class, $this->page()->confirmRun($request, $this->session, 'sql_patch.php', 'Database Patch'));
    }

    public function testAStaleRunTokenShowsTheButtonAgain(): void
    {
        $this->signInAsAdministrator();
        $request = Request::create('/acl_upgrade.php', 'POST', ['upgrade_run' => '1', 'csrf_token_form' => 'stale']);

        $body = $this->body($this->page()->confirmRun($request, $this->session, 'acl_upgrade.php', 'Upgrade Access Controls'));

        $this->assertStringStartsWith('acl_upgrade.php|default|Upgrade Access Controls|expired|', $body);
    }

    public function testTheCommandLineRunsWithoutTheButton(): void
    {
        $page = $this->page(onCommandLine: true);

        $this->assertNull($page->confirmRun(Request::create('/sql_patch.php'), $this->session, 'sql_patch.php', 'Database Patch'));
    }

    public function testBusyAnswersConflictWithTheSite(): void
    {
        $response = $this->page()->busy();

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame('busy|default', $this->body($response));
    }

    private function signInAsAdministrator(): void
    {
        $this->signIn()->attempt(
            Request::create('/sql_patch.php', 'POST', [
                'upgrade_sign_in' => '1',
                'csrf_token_form' => $this->signIn()->formToken($this->session),
                'username' => 'admin',
                'password' => 'pass',
            ])->request,
            $this->session,
        );
    }

    private function signIn(): UpgradeSignIn
    {
        return new UpgradeSignIn($this->checks, 'default', self::RELEASE);
    }

    private function page(bool $onCommandLine = false): UpgradeSignInPage
    {
        return new UpgradeSignInPage(
            $this->signIn(),
            new Environment(new ArrayLoader(['core/upgrade-run.html.twig' => self::RUN_TEMPLATE, 'core/upgrade-busy.html.twig' => self::BUSY_TEMPLATE])),
            'default',
            $onCommandLine,
        );
    }

    private function body(?Response $response): string
    {
        $this->assertInstanceOf(Response::class, $response);
        $body = $response->getContent();
        $this->assertIsString($body);
        return $body;
    }
}
