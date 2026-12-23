<?php

/**
 * Isolated tests for CsrfUtils::verifyFormRequest
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Csrf;

use OpenEMR\Common\Csrf\CsrfUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CsrfFormRequestTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        CsrfUtils::setupCsrfKey($this->session);
    }

    // Regression for #16516: PHP without a php.ini puts cookies in $_REQUEST.
    public function testCookieOnlyRequestPassesWithoutToken(): void
    {
        $request = new Request(cookies: ['PHPSESSID' => 'abc123']);
        $this->assertTrue(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testQueryParamsWithoutTokenFail(): void
    {
        $request = new Request(query: ['name' => 'smith']);
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testPostBodyWithoutTokenFails(): void
    {
        $request = new Request(request: ['name' => 'smith']);
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testValidTokenInQueryPasses(): void
    {
        $token = CsrfUtils::collectCsrfToken($this->session);
        $request = new Request(query: ['csrf_token_form' => $token]);
        $this->assertTrue(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testValidTokenInBodyPasses(): void
    {
        $token = CsrfUtils::collectCsrfToken($this->session);
        $request = new Request(request: ['csrf_token_form' => $token]);
        $this->assertTrue(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testTokenInCookieDoesNotCount(): void
    {
        $token = CsrfUtils::collectCsrfToken($this->session);
        $request = new Request(
            query: ['name' => 'smith'],
            cookies: ['csrf_token_form' => $token],
        );
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testEmptyPostWithoutTokenFails(): void
    {
        $request = new Request(server: ['REQUEST_METHOD' => 'POST']);
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testNonFormPostWithoutTokenFails(): void
    {
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'],
            content: '{"name":"smith"}',
        );
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    // Regression for #16607: the override used to make a POST look like a plain GET navigation.
    public function testEmptyPostOverriddenToGetFails(): void
    {
        $request = new Request(server: [
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET',
        ]);
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testNonFormPostOverriddenToGetFails(): void
    {
        $request = new Request(
            server: [
                'REQUEST_METHOD' => 'POST',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET',
            ],
            content: '{"name":"smith"}',
        );
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testArrayValuedTokenInQueryIsRejectedWithoutThrowing(): void
    {
        $request = new Request(query: ['csrf_token_form' => ['x']]);
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }

    public function testArrayValuedTokenInBodyIsRejectedWithoutThrowing(): void
    {
        $request = new Request(
            request: ['csrf_token_form' => ['x']],
            server: ['REQUEST_METHOD' => 'POST'],
        );
        $this->assertFalse(CsrfUtils::verifyFormRequest($request, $this->session));
    }
}
