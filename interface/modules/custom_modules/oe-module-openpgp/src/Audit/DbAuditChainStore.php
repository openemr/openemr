<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Audit;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbAuditChainStore implements AuditChainStoreInterface
{
    public function last(): ?AuditChainEntry
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `id`, `prev_hash`, `payload`, `entry_hash`, `site_signature`
             FROM `openpgp_audit_chain`
             ORDER BY `id` DESC
             LIMIT 1',
        );
        return $this->map($row);
    }

    public function append(string $prevHash, string $payload, string $entryHash): AuditChainEntry
    {
        SmartcardSchema::ensure();
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_audit_chain` (`prev_hash`, `payload`, `entry_hash`)
             VALUES (?, ?, ?)',
            [$prevHash, $payload, $entryHash],
        );
        return new AuditChainEntry($id, $prevHash, $payload, $entryHash);
    }

    public function all(): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `prev_hash`, `payload`, `entry_hash`, `site_signature`
             FROM `openpgp_audit_chain`
             ORDER BY `id` ASC',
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

    public function replacePayload(int $id, string $payload): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_audit_chain` SET `payload` = ? WHERE `id` = ?',
            [$payload, $id],
        );
    }

    public function attachSignature(int $id, string $signature): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_audit_chain` SET `site_signature` = ?, `signed_at` = NOW() WHERE `id` = ?',
            [$signature, $id],
        );
    }

    private function map(mixed $row): ?AuditChainEntry
    {
        if (!is_array($row) || $row === []) {
            return null;
        }
        $id = $row['id'] ?? null;
        $prev = $row['prev_hash'] ?? null;
        $payload = $row['payload'] ?? null;
        $hash = $row['entry_hash'] ?? null;
        if (!is_string($prev) || !is_string($payload) || !is_string($hash)) {
            return null;
        }
        $nid = is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : 0);
        $sig = $row['site_signature'] ?? null;
        return new AuditChainEntry($nid, $prev, $payload, $hash, is_string($sig) ? $sig : null);
    }
}
