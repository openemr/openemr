<?php

/**
 * A provider-independent view of an external user, mapped from ID token claims.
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

final readonly class NormalizedIdentity
{
    /**
     * @param string $externalId the sub claim
     * @param string $issuer the iss claim
     * @param string $email empty when the token carries none
     * @param string $displayName empty when the token carries none
     * @param ?string $tenantId the provider's tenant, such as GCIP's firebase.tenant
     * @throws \DomainException when $externalId or $issuer is empty
     */
    public function __construct(
        public string $externalId,
        public string $issuer,
        public string $email = '',
        public bool $emailVerified = false,
        public string $displayName = '',
        public ?string $tenantId = null,
    ) {
        if ($externalId === '') {
            throw new \DomainException('External ID (sub) must not be empty');
        }
        if ($issuer === '') {
            throw new \DomainException('Issuer (iss) must not be empty');
        }
    }
}
