<?php

/**
 * Isolated tests for the form token ControllerRouter requires on writes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalDecisionRules;

use OpenEMR\ClinicalDecisionRules\Interface\ControllerRouter;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ControllerRouterFormTokenTest extends TestCase
{
    private Session $session;
    private ControllerRouter $router;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        CsrfUtils::setupCsrfKey($this->session);
        $this->router = new ControllerRouter($this->session);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function writeActionProvider(): array
    {
        return [
            'alerts submitactmgr' => ['alerts', 'submitactmgr'],
            'edit submit_summary' => ['edit', 'submit_summary'],
            'edit submit_intervals' => ['edit', 'submit_intervals'],
            'edit submit_criteria' => ['edit', 'submit_criteria'],
            'edit submit_action' => ['edit', 'submit_action'],
            'edit delete_filter' => ['edit', 'delete_filter'],
            'edit delete_target' => ['edit', 'delete_target'],
            'edit delete_action' => ['edit', 'delete_action'],
            'ajax commitChanges' => ['ajax', 'commitChanges'],
            'ajax deletePlan' => ['ajax', 'deletePlan'],
            'ajax togglePlanStatus' => ['ajax', 'togglePlanStatus'],
            'mixed-case controller and action' => ['Edit', 'DELETE_FILTER'],
            'lower-case ajax action' => ['AJAX', 'deleteplan'],
            'edit action without underscores' => ['edit', 'submitsummary'],
            'edit action with extra underscores' => ['edit', 'delete__filter'],
            'ajax action with underscores added' => ['ajax', 'delete_plan'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function readActionProvider(): array
    {
        return [
            'alerts listactmgr' => ['alerts', 'listactmgr'],
            'edit summary' => ['edit', 'summary'],
            'edit filter' => ['edit', 'filter'],
            'edit codes' => ['edit', 'codes'],
            'ajax getNonCQMPlans' => ['ajax', 'getNonCQMPlans'],
            'ajax getPlanStatus' => ['ajax', 'getPlanStatus'],
            'browse plans_config' => ['browse', 'plans_config'],
            'detail view' => ['detail', 'view'],
            'empty action' => ['edit', ''],
            'action name under another controller' => ['browse', 'delete_filter'],
        ];
    }

    #[DataProvider('writeActionProvider')]
    public function testWriteActionsAreRecognized(string $controller, string $action): void
    {
        $this->assertTrue($this->router->isWriteAction($controller, $action));
    }

    #[DataProvider('readActionProvider')]
    public function testReadActionsAreNotWrites(string $controller, string $action): void
    {
        $this->assertFalse($this->router->isWriteAction($controller, $action));
    }

    public function testPostWithTokenInBodyPasses(): void
    {
        $request = Request::create('/', 'POST', ['csrf_token_form' => $this->token()]);
        $this->assertTrue($this->router->hasValidFormToken($request, $this->session));
    }

    public function testPostWithTokenInHeaderPasses(): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_X_CSRF_TOKEN' => $this->token()]);
        $this->assertTrue($this->router->hasValidFormToken($request, $this->session));
    }

    public function testPostWithoutTokenFails(): void
    {
        $request = Request::create('/', 'POST', ['id' => '1']);
        $this->assertFalse($this->router->hasValidFormToken($request, $this->session));
    }

    public function testPostWithWrongTokenFails(): void
    {
        $request = Request::create('/', 'POST', ['csrf_token_form' => 'not-the-token']);
        $this->assertFalse($this->router->hasValidFormToken($request, $this->session));
    }

    public function testPostWithArrayTokenFails(): void
    {
        $request = Request::create('/', 'POST', ['csrf_token_form' => [$this->token()]]);
        $this->assertFalse($this->router->hasValidFormToken($request, $this->session));
    }

    public function testGetWithValidTokenFails(): void
    {
        $request = Request::create('/', 'GET', ['csrf_token_form' => $this->token()]);
        $this->assertFalse($this->router->hasValidFormToken($request, $this->session));
    }

    public function testRouteRefusesWriteWithoutToken(): void
    {
        $request = Request::create('/index.php?action=edit!delete_filter&id=1&guid=abc', 'GET');
        $this->expectException(CsrfInvalidException::class);
        $this->router->route($request);
    }

    public function testRouteRefusesAjaxWriteWithoutToken(): void
    {
        $request = Request::create('/index.php?action=ajax!deletePlan&plan_id=1', 'POST');
        $this->expectException(CsrfInvalidException::class);
        $this->router->route($request);
    }

    private function token(): string
    {
        return CsrfUtils::collectCsrfToken($this->session);
    }
}
