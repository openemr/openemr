<?php

/**
 * Persistence for openpgp_signatures via QueryUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Signature;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final class DbSignatureRepository implements SignatureRepositoryInterface
{
    public function store(SignatureRecord $record): SignatureRecord
    {
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_signatures`
                (`target_type`, `target_id`, `key_fingerprint`, `payload`, `payload_sha3_512`, `armored_signature`)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $record->targetType->value,
                $record->targetId,
                $record->keyFingerprint,
                $record->payload,
                $record->payloadSha3512,
                $record->armoredSignature,
            ],
        );
        if ($id <= 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: store signature');
        }
        return new SignatureRecord(
            $record->targetType,
            $record->targetId,
            $record->keyFingerprint,
            $record->payloadSha3512,
            $record->armoredSignature,
            $record->payload,
            $id,
        );
    }

    public function findByTarget(SignatureTargetType $type, int $targetId): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `target_type`, `target_id`, `key_fingerprint`, `payload`, `payload_sha3_512`, `armored_signature`
             FROM `openpgp_signatures`
             WHERE `target_type` = ? AND `target_id` = ?
             ORDER BY `id` ASC',
            [$type->value, $targetId],
        );
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $mapped = $this->mapRow($row);
            if ($mapped !== null) {
                $out[] = $mapped;
            }
        }
        return $out;
    }

    /**
     * E-sign signature IDs that have an OpenPGP row for a given esign table row.
     *
     * @return list<int>
     */
    public function findEsignSignatureIdsForTable(int|string $tableId, string $tableName): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT DISTINCT s.`target_id` AS signature_id
             FROM `openpgp_signatures` s
             INNER JOIN `esign_signatures` e ON e.`id` = s.`target_id`
             WHERE s.`target_type` = ?
               AND e.`tid` = ?
               AND e.`table` = ?',
            [SignatureTargetType::Esign->value, $tableId, $tableName],
        );
        $ids = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $sid = $row['signature_id'] ?? null;
            if (is_int($sid) || (is_string($sid) && ctype_digit($sid))) {
                $ids[] = (int) $sid;
            }
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRow(array $row): ?SignatureRecord
    {
        $typeRaw = $row['target_type'] ?? null;
        $targetId = $row['target_id'] ?? null;
        $fp = $row['key_fingerprint'] ?? null;
        $hash = $row['payload_sha3_512'] ?? null;
        $sig = $row['armored_signature'] ?? null;
        if (!is_string($typeRaw) || !is_string($fp) || !is_string($hash) || !is_string($sig)) {
            return null;
        }
        $type = SignatureTargetType::tryFrom($typeRaw);
        if ($type === null) {
            return null;
        }
        if (!is_int($targetId) && (!is_string($targetId) || !ctype_digit($targetId))) {
            return null;
        }
        $payload = $row['payload'] ?? null;
        $id = $row['id'] ?? null;
        return new SignatureRecord(
            $type,
            (int) $targetId,
            $fp,
            $hash,
            $sig,
            is_string($payload) ? $payload : null,
            (is_int($id) || (is_string($id) && ctype_digit($id))) ? (int) $id : null,
        );
    }
}
