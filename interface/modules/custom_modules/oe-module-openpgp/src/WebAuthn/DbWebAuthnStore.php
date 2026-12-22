<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbWebAuthnStore implements WebAuthnStoreInterface
{
    public function save(WebAuthnCredential $credential): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `openpgp_webauthn_credentials`
                (`user_id`, `credential_id`, `public_key_pem`, `sign_count`)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                `user_id` = VALUES(`user_id`),
                `public_key_pem` = VALUES(`public_key_pem`),
                `sign_count` = VALUES(`sign_count`),
                `revoked_at` = NULL',
            [
                $credential->userId,
                $credential->credentialId,
                $credential->publicKeyPem,
                $credential->signCount,
            ],
        );
    }

    public function findByCredentialId(string $credentialId): ?WebAuthnCredential
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `user_id`, `credential_id`, `public_key_pem`, `sign_count`, `revoked_at`
             FROM `openpgp_webauthn_credentials`
             WHERE `credential_id` = ?
             LIMIT 1',
            [$credentialId],
        );
        return $this->map($row);
    }

    public function forUser(int $userId): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `user_id`, `credential_id`, `public_key_pem`, `sign_count`, `revoked_at`
             FROM `openpgp_webauthn_credentials`
             WHERE `user_id` = ? AND `revoked_at` IS NULL',
            [$userId],
        );
        $out = [];
        foreach ($rows as $row) {
            $mapped = $this->map($row);
            if ($mapped !== null) {
                $out[] = $mapped;
            }
        }
        return $out;
    }

    private function map(mixed $row): ?WebAuthnCredential
    {
        if (!is_array($row) || $row === []) {
            return null;
        }
        $userId = $row['user_id'] ?? null;
        $cid = $row['credential_id'] ?? null;
        $pem = $row['public_key_pem'] ?? null;
        $count = $row['sign_count'] ?? 0;
        if (!is_string($cid) || !is_string($pem) || $cid === '' || $pem === '') {
            return null;
        }
        $uid = is_int($userId) ? $userId : (is_string($userId) && ctype_digit($userId) ? (int) $userId : 0);
        $signCount = is_int($count) ? $count : (is_string($count) && ctype_digit($count) ? (int) $count : 0);
        $revoked = isset($row['revoked_at']) && is_string($row['revoked_at']) && $row['revoked_at'] !== '';
        return new WebAuthnCredential($uid, $cid, $pem, $signCount, $revoked);
    }
}
