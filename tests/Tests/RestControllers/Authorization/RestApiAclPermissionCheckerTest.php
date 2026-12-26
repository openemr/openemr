<?php

/**
 * Tests RestApiAclPermissionChecker against the installed ACL tables
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\RestControllers\Authorization;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\RestControllers\Authorization\RestApiAclPermissionChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class RestApiAclPermissionCheckerTest extends TestCase
{
    // The test install creates this user with the Administrators ACL group
    private const ADMIN_USERNAME = 'admin';

    public function testAllowsUserWithAccess(): void
    {
        $this->expectNotToPerformAssertions();
        RestApiAclPermissionChecker::getInstance()->check($this->requestFor(self::ADMIN_USERNAME), 'admin', 'users');
    }

    public function testAllowsUserWithRequiredReturnValue(): void
    {
        $this->expectNotToPerformAssertions();
        RestApiAclPermissionChecker::getInstance()->check($this->requestFor(self::ADMIN_USERNAME), 'patients', 'demo', ['write']);
    }

    public function testDeniesUserWithoutAccess(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        RestApiAclPermissionChecker::getInstance()->check($this->requestFor('no-such-user-for-acl-test'), 'admin', 'users');
    }

    private function requestFor(string $username): HttpRestRequest
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', $username);
        $request = HttpRestRequest::create('/apis/default/api/test');
        $request->setSession($session);
        return $request;
    }
}
