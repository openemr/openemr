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

interface WotStoreInterface
{
    public function addAnchor(string $fingerprint, string $label = ''): void;

    /**
     * @return list<string>
     */
    public function anchors(): array;

    public function addCertification(CertificationRecord $record): void;

    /**
     * @return list<CertificationRecord>
     */
    public function certifications(): array;

    public function policy(): TrustPolicy;

    public function savePolicy(TrustPolicy $policy): void;

    public function grantPatient(int $userId, int $pid, int $grantedBy, string $reason, ?DateTimeImmutable $expiresAt): void;

    public function hasPatientGrant(int $userId, int $pid, DateTimeImmutable $now): bool;

    /**
     * @return list<int>
     */
    public function grantedPatientIds(int $userId, DateTimeImmutable $now): array;

    public function logAccess(int $userId, int $pid, AccessDecision $decision): void;

    /**
     * @return list<AccessLogEntry>
     */
    public function accessLog(): array;

    public function recordBreakGlass(int $userId, int $pid, string $reason): void;

    public function hasBreakGlass(int $userId, int $pid): bool;

    /**
     * @return list<int>
     */
    public function breakGlassPatientIds(int $userId): array;

    /**
     * @return list<array{user_id: int, pid: int, reason: string}>
     */
    public function flaggedBreakGlass(): array;

    public function revokeCertification(string $signer, string $signed, DateTimeImmutable $at): void;
}
