<?php

/**
 * openpgp_keys registry: public keys for verify + encrypted secrets for server sign.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

use DateTimeImmutable;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final readonly class DbKeyRegistry implements KeyRegistryInterface, SiteSigningKeyProviderInterface, UserSigningKeyProviderInterface
{
    public function __construct(
        private CryptoInterface $crypto,
    ) {
    }

    public function findByFingerprint(string $fingerprint): ?PublicKeyRecord
    {
        $needle = strtoupper($fingerprint);
        $row = QueryUtils::querySingleRow(
            'SELECT `fingerprint`, `armored_public_key`, `revoked_at`
             FROM `openpgp_keys`
             WHERE UPPER(`fingerprint`) = ?
             LIMIT 1',
            [$needle],
        );
        if (is_array($row) && $row !== []) {
            /** @var array<string, mixed> $row */
            return $this->mapPublic($row);
        }
        return $this->findByFingerprintScan($needle);
    }

    public function all(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `fingerprint`, `armored_public_key`, `revoked_at` FROM `openpgp_keys`',
        );
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $mapped = $this->mapPublic($row);
            if ($mapped !== null) {
                $out[] = $mapped;
            }
        }
        return $out;
    }

    /**
     * Admin listing with verification metadata.
     *
     * @return list<array{
     *   fingerprint: string,
     *   user_id: int|null,
     *   revoked: bool,
     *   verified_by: int|null,
     *   verified_at: string|null,
     *   verification_method: string|null,
     *   has_secret: bool
     * }>
     */
    public function listForAdmin(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `fingerprint`, `user_id`, `revoked_at`, `verified_by`, `verified_at`,
                    `verification_method`, `armored_secret_encrypted`
             FROM `openpgp_keys`
             ORDER BY `id` ASC',
        );
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $fp = $row['fingerprint'] ?? null;
            if (!is_string($fp) || $fp === '') {
                continue;
            }
            $userId = $row['user_id'] ?? null;
            $verifiedBy = $row['verified_by'] ?? null;
            $out[] = [
                'fingerprint' => strtoupper($fp),
                'user_id' => (is_int($userId) || (is_string($userId) && ctype_digit($userId)))
                    ? (int) $userId
                    : null,
                'revoked' => isset($row['revoked_at']) && is_string($row['revoked_at']) && $row['revoked_at'] !== '',
                'verified_by' => (is_int($verifiedBy) || (is_string($verifiedBy) && ctype_digit($verifiedBy)))
                    ? (int) $verifiedBy
                    : null,
                'verified_at' => is_string($row['verified_at'] ?? null) ? (string) $row['verified_at'] : null,
                'verification_method' => is_string($row['verification_method'] ?? null)
                    ? (string) $row['verification_method']
                    : null,
                'has_secret' => is_string($row['armored_secret_encrypted'] ?? null)
                    && (string) $row['armored_secret_encrypted'] !== '',
            ];
        }
        return $out;
    }

    public function getSiteKey(): ?SigningKeyMaterial
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `fingerprint`, `armored_public_key`, `armored_secret_encrypted`, `passphrase_encrypted`, `revoked_at`
             FROM `openpgp_keys`
             WHERE `user_id` IS NULL
               AND `revoked_at` IS NULL
               AND `armored_secret_encrypted` IS NOT NULL
             ORDER BY `id` ASC
             LIMIT 1',
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $this->mapSigning($row);
    }

    public function getUserKey(int $userId): ?SigningKeyMaterial
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `fingerprint`, `armored_public_key`, `armored_secret_encrypted`, `passphrase_encrypted`, `revoked_at`
             FROM `openpgp_keys`
             WHERE `user_id` = ?
               AND `revoked_at` IS NULL
               AND `armored_secret_encrypted` IS NOT NULL
             ORDER BY `id` ASC
             LIMIT 1',
            [$userId],
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $this->mapSigning($row);
    }

    public function userHasRegisteredKey(int $userId): bool
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `id` FROM `openpgp_keys`
             WHERE `user_id` = ? AND `revoked_at` IS NULL
             LIMIT 1',
            [$userId],
        );
        return is_array($row) && $row !== [];
    }

    /**
     * Insert or replace site key material (user_id NULL).
     */
    public function upsertSiteKey(SigningKeyMaterial $material): void
    {
        $this->upsertKey(null, $material);
    }

    public function upsertUserKey(int $userId, SigningKeyMaterial $material): void
    {
        $this->upsertKey($userId, $material);
    }

    /**
     * Register a public-only key (no server-side secret) for verification / recipients.
     */
    public function registerPublicKey(?int $userId, string $fingerprint, string $armoredPublicKey): int
    {
        $fp = strtoupper($fingerprint);
        $existing = $this->existingOwner($fp);
        if ($existing !== null) {
            if ($existing['user_id'] !== $userId) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: key owner mismatch');
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE `openpgp_keys`
                 SET `armored_public_key` = ?
                 WHERE UPPER(`fingerprint`) = ?',
                [$armoredPublicKey, $fp],
            );
            return $existing['id'];
        }
        try {
            return QueryUtils::sqlInsert(
                'INSERT INTO `openpgp_keys`
                    (`user_id`, `fingerprint`, `armored_public_key`)
                 VALUES (?, ?, ?)',
                [$userId, $fp, $armoredPublicKey],
            );
        } catch (SqlQueryException $e) {
            if (!$this->isDuplicateFingerprint($e)) {
                throw $e;
            }
            $raced = $this->existingOwner($fp);
            if ($raced === null) {
                throw $e;
            }
            if ($raced['user_id'] !== $userId) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: key owner mismatch');
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE `openpgp_keys`
                 SET `armored_public_key` = ?
                 WHERE UPPER(`fingerprint`) = ?',
                [$armoredPublicKey, $fp],
            );
            return $raced['id'];
        }
    }

    public function recordFingerprintVerification(
        string $fingerprint,
        int $verifiedByUserId,
        string $method,
        DateTimeImmutable $verifiedAt,
    ): void {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_keys`
             SET `verified_by` = ?, `verified_at` = ?, `verification_method` = ?
             WHERE UPPER(`fingerprint`) = ?',
            [
                $verifiedByUserId,
                $verifiedAt->format('Y-m-d H:i:s'),
                $method,
                strtoupper($fingerprint),
            ],
        );
    }

    public function revokeKey(string $fingerprint, DateTimeImmutable $revokedAt): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_keys` SET `revoked_at` = ? WHERE UPPER(`fingerprint`) = ?',
            [$revokedAt->format('Y-m-d H:i:s'), strtoupper($fingerprint)],
        );
    }

    private function upsertKey(?int $userId, SigningKeyMaterial $material): void
    {
        $secretEnc = $this->crypto->encryptForDatabase($material->armoredSecretKey);
        $passEnc = $this->crypto->encryptForDatabase($material->passphrase);
        $fp = strtoupper($material->fingerprint);
        $existing = $this->existingOwner($fp);
        if ($existing !== null) {
            if ($existing['user_id'] !== $userId) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: key owner mismatch');
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE `openpgp_keys`
                 SET `armored_public_key` = ?,
                     `armored_secret_encrypted` = ?,
                     `passphrase_encrypted` = ?
                 WHERE UPPER(`fingerprint`) = ?',
                [$material->armoredPublicKey, $secretEnc, $passEnc, $fp],
            );
            return;
        }
        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `openpgp_keys`
                    (`user_id`, `fingerprint`, `armored_public_key`, `armored_secret_encrypted`, `passphrase_encrypted`)
                 VALUES (?, ?, ?, ?, ?)',
                [$userId, $fp, $material->armoredPublicKey, $secretEnc, $passEnc],
            );
        } catch (SqlQueryException $e) {
            if (!$this->isDuplicateFingerprint($e)) {
                throw $e;
            }
            $raced = $this->existingOwner($fp);
            if ($raced === null) {
                throw $e;
            }
            if ($raced['user_id'] !== $userId) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: key owner mismatch');
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE `openpgp_keys`
                 SET `armored_public_key` = ?,
                     `armored_secret_encrypted` = ?,
                     `passphrase_encrypted` = ?
                 WHERE UPPER(`fingerprint`) = ?',
                [$material->armoredPublicKey, $secretEnc, $passEnc, $fp],
            );
        }
    }

    private function isDuplicateFingerprint(SqlQueryException $e): bool
    {
        $error = $e->sqlError;
        return str_contains($error, 'Duplicate') || str_contains($error, '1062');
    }

    /**
     * @return array{id: int, user_id: int|null}|null
     */
    private function existingOwner(string $fingerprint): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `id`, `user_id` FROM `openpgp_keys` WHERE UPPER(`fingerprint`) = ? LIMIT 1',
            [$fingerprint],
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        $idRaw = $row['id'] ?? null;
        $id = (is_int($idRaw) || (is_string($idRaw) && ctype_digit($idRaw))) ? (int) $idRaw : 0;
        if ($id <= 0) {
            return null;
        }
        $userRaw = $row['user_id'] ?? null;
        $userId = (is_int($userRaw) || (is_string($userRaw) && ctype_digit($userRaw)))
            ? (int) $userRaw
            : null;
        return ['id' => $id, 'user_id' => $userId];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapPublic(array $row): ?PublicKeyRecord
    {
        $fp = $row['fingerprint'] ?? null;
        $pub = $row['armored_public_key'] ?? null;
        if (!is_string($fp) || !is_string($pub) || $fp === '' || $pub === '') {
            return null;
        }
        $revokedRaw = $row['revoked_at'] ?? null;
        $revokedAt = is_string($revokedRaw) && $revokedRaw !== ''
            ? new DateTimeImmutable($revokedRaw)
            : null;
        return new PublicKeyRecord(strtoupper($fp), $pub, $revokedAt);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapSigning(array $row): ?SigningKeyMaterial
    {
        $fp = $row['fingerprint'] ?? null;
        $pub = $row['armored_public_key'] ?? null;
        $secEnc = $row['armored_secret_encrypted'] ?? null;
        $passEnc = $row['passphrase_encrypted'] ?? null;
        if (!is_string($fp) || !is_string($pub) || !is_string($secEnc) || !is_string($passEnc)) {
            return null;
        }
        if ($secEnc === '' || $passEnc === '') {
            return null;
        }
        $sec = $this->crypto->decryptFromDatabase($secEnc);
        $pass = $this->crypto->decryptFromDatabase($passEnc);
        if ($sec === '' || $pass === '') {
            throw new OpenPgpCryptoException('OpenPGP operation failed: decrypt signing key');
        }
        return new SigningKeyMaterial(strtoupper($fp), $pub, $sec, $pass);
    }

    private function findByFingerprintScan(string $needle): ?PublicKeyRecord
    {
        foreach ($this->all() as $rec) {
            $fp = strtoupper($rec->fingerprint);
            if ($fp === $needle || str_ends_with($fp, $needle) || str_ends_with($needle, $fp)) {
                return $rec;
            }
        }
        return null;
    }
}
