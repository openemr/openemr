<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbChallengeStore implements ChallengeStoreInterface
{
    public function save(LoginChallenge $challenge): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_login_challenges`
                (`user_id`, `challenge`, `purpose`, `payload`, `created`, `expires_at`)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $challenge->userId,
                $challenge->id,
                $challenge->purpose,
                $challenge->payload,
                $challenge->created->format('Y-m-d H:i:s'),
                $challenge->expiresAt->format('Y-m-d H:i:s'),
            ],
        );
    }

    public function find(string $id): ?LoginChallenge
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `challenge`, `user_id`, `purpose`, `payload`, `created`, `expires_at`, `used_at`
             FROM `openpgp_login_challenges`
             WHERE `challenge` = ?
             LIMIT 1',
            [$id],
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        /** @var array<string, mixed> $row */
        $challenge = $row['challenge'] ?? null;
        $userId = $row['user_id'] ?? null;
        $purpose = $row['purpose'] ?? null;
        $payload = $row['payload'] ?? null;
        $created = $row['created'] ?? null;
        $expires = $row['expires_at'] ?? null;
        if (
            !is_string($challenge) || !is_string($purpose) || !is_string($payload)
            || !is_string($created) || !is_string($expires)
        ) {
            return null;
        }
        $uid = is_int($userId) ? $userId : (is_string($userId) && ctype_digit($userId) ? (int) $userId : 0);
        $used = $row['used_at'] ?? null;
        return new LoginChallenge(
            $challenge,
            $uid,
            $purpose,
            $payload,
            new DateTimeImmutable($created),
            new DateTimeImmutable($expires),
            is_string($used) && $used !== '' ? new DateTimeImmutable($used) : null,
        );
    }

    public function markUsed(string $id, DateTimeImmutable $usedAt): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_login_challenges` SET `used_at` = ? WHERE `challenge` = ? AND `used_at` IS NULL',
            [$usedAt->format('Y-m-d H:i:s'), $id],
        );
    }
}
