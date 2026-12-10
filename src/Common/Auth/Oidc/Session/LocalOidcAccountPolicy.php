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

    /**
     * The link must still name the same user, and the account must pass
     * the checks every external sign-in applies.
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
        $failure = AuthUtils::checkExternalAccount($users[0] ?? [])->failure;
        return $failure === null ? null : 'user ' . $failure;
    }
}
