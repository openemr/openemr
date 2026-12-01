<?php

/**
 * Default OIDC session policy: the external identity is still linked to the
 * session's user, and that account still passes the checks sign-in applies.
 *
 * Without this, an account an administrator disabled or unlinked would stay
 * signed in for as long as the browser kept presenting fresh ID tokens.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LocalOidcAccountPolicy implements OidcAccountPolicyInterface
{
    public function __construct(
        private ExternalIdentityRepository $identityRepository,
    ) {
    }

    public function denyReason(ExternalIdentityMapping $identity): ?string
    {
        $link = $this->identityRepository->findByExternal($identity->issuer, $identity->externalId);
        if (!$link instanceof ExternalIdentityMapping) {
            return 'external identity is no longer linked';
        }
        if ($link->userId !== $identity->userId) {
            return 'external identity is now linked to another user';
        }

        $user = QueryUtils::querySingleRow(
            'SELECT `id`, `username`, `active` FROM `users` WHERE `id` = ?',
            [$identity->userId],
            log: false,
        );
        if (!is_array($user)) {
            return 'user is not in user table';
        }

        $status = AuthUtils::checkExternalAccount($user);
        return $status->failure === null ? null : 'user ' . $status->failure;
    }
}
