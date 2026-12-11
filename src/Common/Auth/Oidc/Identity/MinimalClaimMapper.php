<?php

/**
 * Maps only the claims every OIDC provider sends: iss, sub and, when present, email.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Identity;

final readonly class MinimalClaimMapper implements ClaimMapperInterface
{
    public function map(array $claims): NormalizedIdentity
    {
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw ClaimMappingException::missingClaim('sub');
        }
        $iss = $claims['iss'] ?? null;
        if (!is_string($iss) || $iss === '') {
            throw ClaimMappingException::missingClaim('iss');
        }
        $email = $claims['email'] ?? null;

        return new NormalizedIdentity(
            externalId: $sub,
            issuer: $iss,
            email: is_string($email) ? $email : '',
            emailVerified: ($claims['email_verified'] ?? null) === true,
        );
    }

    public function supports(array $claims): bool
    {
        return is_string($claims['sub'] ?? null) && is_string($claims['iss'] ?? null);
    }
}
