<?php

/**
 * Lets an OIDC session continue only while its identity link and local account still allow sign-in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LocalOidcAccountPolicy implements OidcAccountPolicyInterface
{
    public function __construct(
        private ExternalIdentityRepository $identityRepository,
    ) {
    }

    /**
     * The account checks match Google sign-in's: active, in an auth group and
     * an access-control group, and configured for login.
     */
    public function denyReason(ExternalIdentityMapping $identity): ?string
    {
        $link = $this->identityRepository->findByExternal($identity->issuer, $identity->externalId);
        if (!$link instanceof ExternalIdentityMapping) {
            return 'external identity is no longer linked';
        }
        if ($link->userId !== $identity->userId) {
            return 'external identity is now linked to another user';
        }

        $users = QueryUtils::fetchRecords(
            'SELECT `username`, `active` FROM `users` WHERE `id` = ?',
            [$identity->userId],
            true,
        );
        $user = $users[0] ?? [];
        $username = $user['username'] ?? null;
        if (!is_string($username) || $username === '') {
            return 'user is not in the user table';
        }
        if (!in_array($user['active'] ?? null, [1, '1'], true)) {
            return 'user is not active';
        }

        $groups = QueryUtils::fetchRecords('SELECT `name` FROM `groups` WHERE BINARY `user` = ?', [$username], true);
        $authGroup = $groups[0]['name'] ?? null;
        if (!is_string($authGroup) || $authGroup === '') {
            return 'user does not belong to a group';
        }

        $aclGroups = AclExtended::aclGetGroupTitles($username);
        if (!is_array($aclGroups) || $aclGroups === []) {
            return 'user is not in any phpGACL groups';
        }

        $secure = QueryUtils::fetchRecords(
            'SELECT `password` FROM `users_secure` WHERE BINARY `username` = ?',
            [$username],
            true,
        );
        $hash = $secure[0]['password'] ?? null;
        if (!is_string($hash) || $hash === '') {
            return 'user is not configured for login';
        }

        return null;
    }
}
