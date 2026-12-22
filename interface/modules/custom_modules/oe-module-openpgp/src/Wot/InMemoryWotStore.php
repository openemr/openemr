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

final class InMemoryWotStore implements WotStoreInterface
{
    /** @var list<string> */
    private array $anchors = [];

    /** @var list<CertificationRecord> */
    private array $certs = [];

    private TrustPolicy $policy;

    /** @var list<array{user: int, pid: int, expires: ?DateTimeImmutable}> */
    private array $grants = [];

    /** @var list<AccessLogEntry> */
    private array $log = [];

    /** @var array<string, array{user_id: int, pid: int, reason: string}> */
    private array $breakGlass = [];

    public function __construct(?TrustPolicy $policy = null)
    {
        $this->policy = $policy ?? new TrustPolicy();
    }

    public function addAnchor(string $fingerprint, string $label = ''): void
    {
        $fp = strtoupper($fingerprint);
        if (!in_array($fp, $this->anchors, true)) {
            $this->anchors[] = $fp;
        }
    }

    public function anchors(): array
    {
        return $this->anchors;
    }

    public function addCertification(CertificationRecord $record): void
    {
        $this->certs[] = $record;
    }

    public function certifications(): array
    {
        return $this->certs;
    }

    public function policy(): TrustPolicy
    {
        return $this->policy;
    }

    public function savePolicy(TrustPolicy $policy): void
    {
        $this->policy = $policy;
    }

    public function grantPatient(int $userId, int $pid, int $grantedBy, string $reason, ?DateTimeImmutable $expiresAt): void
    {
        $this->grants[] = ['user' => $userId, 'pid' => $pid, 'expires' => $expiresAt];
    }

    public function hasPatientGrant(int $userId, int $pid, DateTimeImmutable $now): bool
    {
        foreach ($this->grants as $grant) {
            if ($grant['user'] === $userId && $grant['pid'] === $pid) {
                if ($grant['expires'] === null || $grant['expires'] > $now) {
                    return true;
                }
            }
        }
        return false;
    }

    public function grantedPatientIds(int $userId, DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($this->grants as $grant) {
            if ($grant['user'] === $userId && ($grant['expires'] === null || $grant['expires'] > $now)) {
                $out[] = $grant['pid'];
            }
        }
        return array_values(array_unique($out));
    }

    public function logAccess(int $userId, int $pid, AccessDecision $decision): void
    {
        $this->log[] = new AccessLogEntry($userId, $pid, $decision);
    }

    public function accessLog(): array
    {
        return $this->log;
    }

    public function recordBreakGlass(int $userId, int $pid, string $reason): void
    {
        $this->breakGlass[$userId . ':' . $pid] = [
            'user_id' => $userId,
            'pid' => $pid,
            'reason' => $reason,
        ];
    }

    public function hasBreakGlass(int $userId, int $pid): bool
    {
        return isset($this->breakGlass[$userId . ':' . $pid]);
    }

    public function breakGlassPatientIds(int $userId): array
    {
        $out = [];
        foreach ($this->breakGlass as $row) {
            if ($row['user_id'] === $userId) {
                $out[] = $row['pid'];
            }
        }
        return array_values(array_unique($out));
    }

    public function flaggedBreakGlass(): array
    {
        return array_values($this->breakGlass);
    }

    public function revokeCertification(string $signer, string $signed, DateTimeImmutable $at): void
    {
        $updated = [];
        foreach ($this->certs as $cert) {
            if (
                strtoupper($cert->signerFingerprint) === strtoupper($signer)
                && strtoupper($cert->signedFingerprint) === strtoupper($signed)
            ) {
                $updated[] = new CertificationRecord(
                    $cert->signerFingerprint,
                    $cert->signedFingerprint,
                    $cert->notations,
                    $cert->expiresAt,
                    $at,
                );
            } else {
                $updated[] = $cert;
            }
        }
        $this->certs = $updated;
    }
}
