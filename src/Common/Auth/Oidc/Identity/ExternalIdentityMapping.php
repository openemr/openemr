<?php

/**
 * A link between a local user and one external identity (issuer and subject).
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

use OpenEMR\Common\Utils\ValidationUtils;

final readonly class ExternalIdentityMapping
{
    /**
     * @param int $userId users.id of the local user the identity signs in as
     * @param string $issuer the iss claim
     * @param string $externalId the sub claim
     * @param ?string $email the email claim when the link was made, for reference only
     * @throws \DomainException when $userId is not positive or $issuer or $externalId is empty
     */
    public function __construct(
        public int $userId,
        public string $issuer,
        public string $externalId,
        public ?string $email = null,
    ) {
        if ($userId <= 0) {
            throw new \DomainException('User ID must be positive');
        }
        if ($issuer === '') {
            throw new \DomainException('Issuer must not be empty');
        }
        if ($externalId === '') {
            throw new \DomainException('External ID must not be empty');
        }
    }

    /**
     * @param array<mixed> $row an oidc_external_identity row
     * @throws \DomainException when a column is missing or has the wrong type
     */
    public static function fromDatabaseRow(array $row): self
    {
        $userId = ValidationUtils::parsePositiveInt($row['user_id'] ?? null);
        if ($userId === null) {
            throw new \DomainException('Row has no positive user_id');
        }
        $issuer = $row['issuer'] ?? null;
        if (!is_string($issuer)) {
            throw new \DomainException('Row has no issuer');
        }
        $externalId = $row['external_id'] ?? null;
        if (!is_string($externalId)) {
            throw new \DomainException('Row has no external_id');
        }
        $email = $row['email'] ?? null;

        return new self($userId, $issuer, $externalId, is_string($email) ? $email : null);
    }
}
