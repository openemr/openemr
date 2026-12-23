<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbWotStore implements WotStoreInterface
{
    public function addAnchor(string $fingerprint, string $label = ''): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `openpgp_trust_anchors` (`fingerprint`, `label`)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `label` = VALUES(`label`)',
            [strtoupper($fingerprint), $label],
        );
    }

    public function anchors(): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords('SELECT `fingerprint` FROM `openpgp_trust_anchors`');
        $out = [];
        foreach ($rows as $row) {
            $fp = $row['fingerprint'] ?? null;
            if (is_string($fp) && $fp !== '') {
                $out[] = strtoupper($fp);
            }
        }
        return $out;
    }

    public function addCertification(CertificationRecord $record): void
    {
        SmartcardSchema::ensure();
        $notations = json_encode($record->notations);
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_key_signatures`
                (`signer_fingerprint`, `signed_fingerprint`, `armored_signature`, `signed_key_armored`,
                 `notations`, `expires_at`, `revoked_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                strtoupper($record->signerFingerprint),
                strtoupper($record->signedFingerprint),
                '',
                '',
                is_string($notations) ? $notations : '{}',
                $record->expiresAt?->format('Y-m-d H:i:s'),
                $record->revokedAt?->format('Y-m-d H:i:s'),
            ],
        );
    }

    public function storeVerifiedCertification(
        CertificationRecord $record,
        string $armoredSignature,
        string $signedKeyArmored,
    ): void {
        SmartcardSchema::ensure();
        $notations = json_encode($record->notations);
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_key_signatures`
                (`signer_fingerprint`, `signed_fingerprint`, `armored_signature`, `signed_key_armored`,
                 `notations`, `expires_at`)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                strtoupper($record->signerFingerprint),
                strtoupper($record->signedFingerprint),
                $armoredSignature,
                $signedKeyArmored,
                is_string($notations) ? $notations : '{}',
                $record->expiresAt?->format('Y-m-d H:i:s'),
            ],
        );
    }

    public function certifications(): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `signer_fingerprint`, `signed_fingerprint`, `notations`, `expires_at`, `revoked_at`
             FROM `openpgp_key_signatures`',
        );
        $out = [];
        foreach ($rows as $row) {
            $signer = $row['signer_fingerprint'] ?? null;
            $signed = $row['signed_fingerprint'] ?? null;
            if (!is_string($signer) || !is_string($signed)) {
                continue;
            }
            $notes = [];
            $raw = $row['notations'] ?? null;
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $k => $v) {
                        if (is_string($k) && is_string($v)) {
                            $notes[$k] = $v;
                        }
                    }
                }
            }
            $exp = $row['expires_at'] ?? null;
            $rev = $row['revoked_at'] ?? null;
            $out[] = new CertificationRecord(
                strtoupper($signer),
                strtoupper($signed),
                $notes,
                is_string($exp) && $exp !== '' ? new DateTimeImmutable($exp) : null,
                is_string($rev) && $rev !== '' ? new DateTimeImmutable($rev) : null,
            );
        }
        return $out;
    }

    public function policy(): TrustPolicy
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `min_signers`, `max_hops`, `require_two_hop_verification`
             FROM `openpgp_trust_policies`
             ORDER BY `id` DESC
             LIMIT 1',
        );
        if (!is_array($row) || $row === []) {
            return new TrustPolicy();
        }
        return new TrustPolicy(
            $this->intVal($row['min_signers'] ?? 1, 1),
            $this->intVal($row['max_hops'] ?? 2, 2),
            $this->intVal($row['require_two_hop_verification'] ?? 1, 1) === 1,
        );
    }

    public function savePolicy(TrustPolicy $policy): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_trust_policies`
                (`min_signers`, `max_hops`, `require_two_hop_verification`)
             VALUES (?, ?, ?)',
            [$policy->minSigners, $policy->maxHops, $policy->requireTwoHopVerification ? 1 : 0],
        );
    }

    public function grantPatient(int $userId, int $pid, int $grantedBy, string $reason, ?DateTimeImmutable $expiresAt): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_wot_patient_grants`
                (`user_id`, `pid`, `granted_by`, `reason`, `expires_at`)
             VALUES (?, ?, ?, ?, ?)',
            [$userId, $pid, $grantedBy, $reason, $expiresAt?->format('Y-m-d H:i:s')],
        );
    }

    public function hasPatientGrant(int $userId, int $pid, DateTimeImmutable $now): bool
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `id` FROM `openpgp_wot_patient_grants`
             WHERE `user_id` = ? AND `pid` = ?
               AND (`expires_at` IS NULL OR `expires_at` > ?)
             LIMIT 1',
            [$userId, $pid, $now->format('Y-m-d H:i:s')],
        );
        return is_array($row) && $row !== [];
    }

    public function grantedPatientIds(int $userId, DateTimeImmutable $now): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `pid` FROM `openpgp_wot_patient_grants`
             WHERE `user_id` = ?
               AND (`expires_at` IS NULL OR `expires_at` > ?)',
            [$userId, $now->format('Y-m-d H:i:s')],
        );
        $out = [];
        foreach ($rows as $row) {
            $pid = $row['pid'] ?? null;
            if (is_int($pid)) {
                $out[] = $pid;
            } elseif (is_string($pid) && ctype_digit($pid)) {
                $out[] = (int) $pid;
            }
        }
        return array_values(array_unique($out));
    }

    public function logAccess(int $userId, int $pid, AccessDecision $decision): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_wot_access_log`
                (`user_id`, `pid`, `allowed`, `trust_level`, `trust_path`, `supervisor`, `reason`, `break_glass`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $pid,
                $decision->allowed ? 1 : 0,
                $decision->level->value,
                $decision->trustPath,
                $decision->supervisor,
                $decision->reason,
                $decision->breakGlass ? 1 : 0,
            ],
        );
    }

    public function accessLog(): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `user_id`, `pid`, `allowed`, `trust_level`, `trust_path`, `supervisor`, `reason`, `break_glass`
             FROM `openpgp_wot_access_log`
             ORDER BY `id` ASC',
        );
        $out = [];
        foreach ($rows as $row) {
            $levelRaw = $row['trust_level'] ?? 'unknown';
            $level = is_string($levelRaw) ? (TrustLevel::tryFrom($levelRaw) ?? TrustLevel::Unknown) : TrustLevel::Unknown;
            $decision = new AccessDecision(
                $this->intVal($row['allowed'] ?? 0, 0) === 1,
                $level,
                is_string($row['trust_path'] ?? null) ? (string) $row['trust_path'] : '',
                is_string($row['supervisor'] ?? null) ? (string) $row['supervisor'] : null,
                is_string($row['reason'] ?? null) ? (string) $row['reason'] : '',
                $this->intVal($row['break_glass'] ?? 0, 0) === 1,
            );
            $out[] = new AccessLogEntry(
                $this->intVal($row['user_id'] ?? 0, 0),
                $this->intVal($row['pid'] ?? 0, 0),
                $decision,
            );
        }
        return $out;
    }

    public function recordBreakGlass(int $userId, int $pid, string $reason): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_break_glass` (`user_id`, `pid`, `reason`, `flagged_for_review`)
             VALUES (?, ?, ?, 1)',
            [$userId, $pid, $reason],
        );
    }

    public function hasBreakGlass(int $userId, int $pid): bool
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `id` FROM `openpgp_break_glass`
             WHERE `user_id` = ? AND `pid` = ? AND `flagged_for_review` = 1
             LIMIT 1',
            [$userId, $pid],
        );
        return is_array($row) && $row !== [];
    }

    public function breakGlassPatientIds(int $userId): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `pid` FROM `openpgp_break_glass`
             WHERE `user_id` = ? AND `flagged_for_review` = 1',
            [$userId],
        );
        $out = [];
        foreach ($rows as $row) {
            $pid = $row['pid'] ?? null;
            if (is_int($pid)) {
                $out[] = $pid;
            } elseif (is_string($pid) && ctype_digit($pid)) {
                $out[] = (int) $pid;
            }
        }
        return array_values(array_unique($out));
    }

    public function flaggedBreakGlass(): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `user_id`, `pid`, `reason` FROM `openpgp_break_glass`
             WHERE `flagged_for_review` = 1
             ORDER BY `id` DESC',
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user_id' => $this->intVal($row['user_id'] ?? 0, 0),
                'pid' => $this->intVal($row['pid'] ?? 0, 0),
                'reason' => is_string($row['reason'] ?? null) ? $row['reason'] : '',
            ];
        }
        return $out;
    }

    public function revokeCertification(string $signer, string $signed, DateTimeImmutable $at): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_key_signatures`
             SET `revoked_at` = ?
             WHERE UPPER(`signer_fingerprint`) = ? AND UPPER(`signed_fingerprint`) = ?',
            [$at->format('Y-m-d H:i:s'), strtoupper($signer), strtoupper($signed)],
        );
    }

    private function intVal(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        return $default;
    }
}
