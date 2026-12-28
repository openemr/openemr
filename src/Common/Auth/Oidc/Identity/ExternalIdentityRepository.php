<?php

/**
 * Reads the links between local users and external OIDC identities.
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

use OpenEMR\Common\Database\QueryUtils;

class ExternalIdentityRepository
{
    /**
     * Matches on the SHA-256 columns, which compare bytes: the text columns'
     * collation ignores case, and OIDC subjects are case-sensitive.
     *
     * @throws \DomainException when the stored row is malformed
     */
    public function findByExternal(string $issuer, string $externalId): ?ExternalIdentityMapping
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                `user_id`,
                `issuer`,
                `external_id`,
                `email`
            FROM `oidc_external_identity`
            WHERE
                `issuer_sha256` = UNHEX(SHA2(?, 256))
                AND `external_id_sha256` = UNHEX(SHA2(?, 256))
            SQL,
            [$issuer, $externalId],
            true,
        );

        return $rows === [] ? null : ExternalIdentityMapping::fromDatabaseRow($rows[0]);
    }
}
