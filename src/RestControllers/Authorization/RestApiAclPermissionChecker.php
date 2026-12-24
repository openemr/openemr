<?php

/**
 * ACL check for REST and FHIR route handlers
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Igor Mukhin <igor.mukhin@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025-2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\Authorization;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\Traits\SingletonTrait;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Usage:
 *   RestApiAclPermissionChecker::getInstance()->check($request, 'admin', 'users');
 *   RestApiAclPermissionChecker::getInstance()->check($request, 'patients', 'docs', ['write', 'addonly']);
 */
class RestApiAclPermissionChecker
{
    use SingletonTrait;

    /**
     * Checks the request's user against the ACL, and throws when access is denied.
     *
     * @param string|list<string> $aclPermission the ACL return value(s) to require, such as 'write'
     * @throws AccessDeniedHttpException
     */
    public function check(
        HttpRestRequest $request,
        string $section,
        string $value,
        string|array $aclPermission = '',
    ): void {
        $user = $request->getSession()->get('authUser');
        // An empty user makes aclCheckCore() fall back to the active session's user
        if (AclMain::aclCheckCore($section, $value, is_string($user) ? $user : '', $aclPermission)) {
            return;
        }

        throw new AccessDeniedHttpException('Organization policy does not have permit access resource');
    }
}
