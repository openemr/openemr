<?php

/**
 * Computes Web of Trust paths from trust anchors.
 *
 * Path length 1 (direct anchor signature) is anchor-signed.
 * Path length 2 is one hop. Path length 3 is two hops.
 * Notations are trusted only when the signer is a trust anchor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

use DateTimeImmutable;

final class WotPolicyEngine
{
    /**
     * @param list<string> $anchors
     * @param list<CertificationRecord> $certifications
     * @param list<string> $subjectFingerprints
     */
    public function pathFor(
        array $anchors,
        array $certifications,
        array $subjectFingerprints,
        TrustPolicy $policy,
        DateTimeImmutable $now,
        int $maxHopsSetting,
    ): TrustPath {
        $anchorSet = [];
        foreach ($anchors as $anchor) {
            $anchorSet[strtoupper($anchor)] = true;
        }
        $subjects = [];
        foreach ($subjectFingerprints as $fp) {
            $subjects[strtoupper($fp)] = true;
        }
        if ($subjects === []) {
            return new TrustPath(TrustLevel::Unknown, [], 99);
        }
        foreach (array_keys($subjects) as $subject) {
            if (isset($anchorSet[$subject])) {
                return new TrustPath(TrustLevel::AnchorSigned, [$subject], 0, [], $subject);
            }
        }

        $maxPathLen = min($policy->maxHops, $maxHopsSetting) + 1;
        $valid = [];
        foreach ($certifications as $cert) {
            if ($cert->isValidAt($now)) {
                $valid[] = $cert;
            }
        }

        $best = null;
        foreach (array_keys($subjects) as $subject) {
            $found = $this->shortestPath($anchorSet, $valid, $subject, $maxPathLen);
            if ($found !== null && ($best === null || $found->hops < $best->hops)) {
                $best = $found;
            }
        }
        if ($best === null) {
            return new TrustPath(TrustLevel::Unknown, array_keys($subjects), 99);
        }

        $signerCount = $this->directSignerCount($valid, array_keys($subjects), $now);
        if ($signerCount < $policy->minSigners) {
            return new TrustPath(TrustLevel::Unknown, $best->fingerprints, $best->hops);
        }

        $notations = $this->trustedNotations($valid, array_keys($subjects), $anchorSet);
        $level = match ($best->hops) {
            1 => TrustLevel::AnchorSigned,
            2 => TrustLevel::OneHop,
            3 => TrustLevel::TwoHops,
            default => TrustLevel::Unknown,
        };
        if ($best->hops - 1 > min($policy->maxHops, $maxHopsSetting) && $best->hops > 0) {
            $level = TrustLevel::Unknown;
        }
        $supervisor = $best->fingerprints[0] ?? null;
        return new TrustPath($level, $best->fingerprints, $best->hops, $notations, $supervisor);
    }

    /**
     * @param array<string, true> $anchorSet
     * @param list<CertificationRecord> $valid
     */
    private function shortestPath(array $anchorSet, array $valid, string $subject, int $maxPathLen): ?TrustPath
    {
        $adj = [];
        foreach ($valid as $cert) {
            $signer = strtoupper($cert->signerFingerprint);
            $signed = strtoupper($cert->signedFingerprint);
            $adj[$signer][] = $signed;
        }
        $queue = [];
        foreach (array_keys($anchorSet) as $anchor) {
            $queue[] = [$anchor];
        }
        $seen = $anchorSet;
        while ($queue !== []) {
            $path = array_shift($queue);
            $tail = $path[array_key_last($path)];
            if ($tail === $subject) {
                $hops = count($path) - 1;
                return new TrustPath(TrustLevel::Unknown, $path, $hops);
            }
            if (count($path) - 1 >= $maxPathLen) {
                continue;
            }
            foreach ($adj[$tail] ?? [] as $next) {
                if (isset($seen[$next]) && $next !== $subject) {
                    continue;
                }
                $seen[$next] = true;
                $queue[] = [...$path, $next];
            }
        }
        return null;
    }

    /**
     * @param list<CertificationRecord> $valid
     * @param list<string> $subjects
     */
    private function directSignerCount(array $valid, array $subjects, DateTimeImmutable $now): int
    {
        $signers = [];
        $subjectSet = array_fill_keys($subjects, true);
        foreach ($valid as $cert) {
            if (!$cert->isValidAt($now)) {
                continue;
            }
            if (isset($subjectSet[strtoupper($cert->signedFingerprint)])) {
                $signers[strtoupper($cert->signerFingerprint)] = true;
            }
        }
        return count($signers);
    }

    /**
     * @param list<CertificationRecord> $valid
     * @param list<string> $subjects
     * @param array<string, true> $anchorSet
     * @return array<string, string>
     */
    private function trustedNotations(array $valid, array $subjects, array $anchorSet): array
    {
        $subjectSet = array_fill_keys($subjects, true);
        $out = [];
        foreach ($valid as $cert) {
            if (!isset($subjectSet[strtoupper($cert->signedFingerprint)])) {
                continue;
            }
            if (!isset($anchorSet[strtoupper($cert->signerFingerprint)])) {
                continue;
            }
            foreach ($cert->notations as $key => $value) {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
