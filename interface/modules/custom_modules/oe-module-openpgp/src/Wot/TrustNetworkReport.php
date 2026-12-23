<?php

/**
 * Summarizes the stored trust graph for the privacy officer.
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

final class TrustNetworkReport
{
    /**
     * @param list<string> $anchors
     * @param list<CertificationRecord> $certs
     * @return array{
     *   edges: list<array{signer: string, signed: string}>,
     *   stale: list<array{signer: string, signed: string, reason: string}>,
     *   unusual: list<string>
     * }
     */
    public function build(array $anchors, array $certs, DateTimeImmutable $now): array
    {
        $anchorSet = [];
        foreach ($anchors as $anchor) {
            $anchorSet[strtoupper($anchor)] = true;
        }
        $edges = [];
        $stale = [];
        $signedBy = [];
        foreach ($certs as $cert) {
            $signer = strtoupper($cert->signerFingerprint);
            $signed = strtoupper($cert->signedFingerprint);
            $edges[] = ['signer' => $signer, 'signed' => $signed];
            $signedBy[$signed][] = $signer;
            if ($cert->revokedAt !== null) {
                $stale[] = ['signer' => $signer, 'signed' => $signed, 'reason' => 'revoked'];
            } elseif ($cert->expiresAt !== null && $cert->expiresAt <= $now) {
                $stale[] = ['signer' => $signer, 'signed' => $signed, 'reason' => 'expired'];
            }
        }
        $unusual = [];
        foreach ($signedBy as $signed => $signers) {
            $fromAnchor = false;
            foreach ($signers as $signer) {
                if (isset($anchorSet[$signer])) {
                    $fromAnchor = true;
                    break;
                }
            }
            if (!$fromAnchor && !isset($anchorSet[$signed])) {
                $unusual[] = $signed . ' has no anchor signature';
            }
            if (count($signers) >= 5) {
                $unusual[] = $signed . ' has ' . count($signers) . ' signers';
            }
        }
        return ['edges' => $edges, 'stale' => $stale, 'unusual' => $unusual];
    }
}
