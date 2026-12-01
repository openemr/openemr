<?php

/**
 * Persistence for external identity mappings (local user ↔ OIDC issuer + subject).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Identity;

use OpenEMR\Common\Database\QueryUtils;

class ExternalIdentityRepository
{
    public const TABLE_NAME = 'oidc_external_identity';

    /**
     * Find a mapping by external identity (issuer + subject).
     *
     * Matches on the SHA-256 columns, which compare exact bytes. The text
     * columns use the table's case- and accent-insensitive collation, but
     * OIDC subjects are case-sensitive, so `Admin` must never match a row
     * linked for `admin`. The hashes are also what the unique key covers,
     * so at most one row matches.
     */
    public function findByExternal(string $issuer, string $externalId): ?ExternalIdentityMapping
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT * FROM `' . self::TABLE_NAME . '`'
            . ' WHERE `issuer_sha256` = UNHEX(SHA2(?, 256)) AND `external_id_sha256` = UNHEX(SHA2(?, 256))',
            [$issuer, $externalId],
        );

        if ($rows === []) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];
        return ExternalIdentityMapping::fromDatabaseRow($row);
    }

    /**
     * Find a mapping by local user ID.
     */
    public function findByUserId(int $userId): ?ExternalIdentityMapping
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT * FROM `' . self::TABLE_NAME . '` WHERE `user_id` = ?',
            [$userId],
        );

        if ($rows === []) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];
        return ExternalIdentityMapping::fromDatabaseRow($row);
    }

    /**
     * Create or update a mapping atomically.
     *
     * Uses INSERT ... ON DUPLICATE KEY UPDATE so a concurrent request
     * hitting the same unique key (user_id or issuer+external_id) results
     * in an update rather than a duplicate-key error or a lost-update race.
     */
    public function save(ExternalIdentityMapping $mapping): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO `oidc_external_identity` (`user_id`, `issuer`, `external_id`, `email`)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE `issuer` = VALUES(`issuer`), `external_id` = VALUES(`external_id`), `email` = VALUES(`email`)
            SQL,
            [$mapping->userId, $mapping->issuer, $mapping->externalId, $mapping->email],
        );
    }

    /**
     * Remove a mapping by local user ID.
     */
    public function remove(int $userId): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `' . self::TABLE_NAME . '` WHERE `user_id` = ?',
            [$userId],
        );
    }
}
