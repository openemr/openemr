<?php

/**
 * What the claim-status table shows from the index, beside the CSV columns.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve Wiig <https://github.com/Steve-Wiig>
 * @copyright Copyright (c) 2026 Steve Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EdiHistory;

/**
 * Gathers the indexed statuses of each claim into one line for the table (#15530 step 2).
 * Nothing is inferred: a claim whose statuses include both an acceptance and a rejection
 * shows both, every source that reported on the claim is listed with its own received date,
 * and a source with no name shows nothing.
 */
final class ClaimStatusSummary
{
    /**
     * @param list<array<mixed>> $statusRows the ack rows joined to their statuses
     * @param list<array<mixed>> $refRows    the ack rows joined to their REF*1K values
     * @return array<string, array{source: string, received: string, result: string, payer_numbers: string}>
     *               keyed by file name and claim reference
     */
    public static function byClaim(array $statusRows, array $refRows): array
    {
        $claims = [];
        $accepted = [];
        $rejected = [];
        $numbers = [];

        foreach ($statusRows as $row) {
            $fileNameRaw = $row['file_name'] ?? '';
            $fileName = is_string($fileNameRaw) ? $fileNameRaw : '';
            $claimRefRaw = $row['claim_reference'] ?? '';
            $claimReference = is_string($claimRefRaw) ? $claimRefRaw : '';
            $key = self::key($fileName, $claimReference);
            $nameRaw = $row['source_name'] ?? '';
            $name = is_string($nameRaw) ? $nameRaw : '';
            $kindRaw = $row['source_kind'] ?? '';
            $kind = is_string($kindRaw) ? $kindRaw : '';
            $receivedRaw = $row['source_received_date'] ?? '';
            $received = is_string($receivedRaw) ? $receivedRaw : '';
            $source = $name === '' ? '' : $name . ' (' . $kind . ')';
            // Keep every source that reported on this claim, each with its own received date.
            // Repeated statuses from one source share that date, so the pair dedupes them.
            $claims[$key] ??= [];
            $claims[$key][$source . "\0" . $received] = ['source' => $source, 'received' => $received];
            $acceptedRaw = $row['accepted'] ?? null;
            if ($acceptedRaw === 1 || $acceptedRaw === '1') {
                $accepted[$key] = true;
            }
            $rejectedRaw = $row['rejected'] ?? null;
            if ($rejectedRaw === 1 || $rejectedRaw === '1') {
                $rejected[$key] = true;
            }
        }

        foreach ($refRows as $row) {
            $fileNameRaw = $row['file_name'] ?? '';
            $fileName = is_string($fileNameRaw) ? $fileNameRaw : '';
            $claimRefRaw = $row['claim_reference'] ?? '';
            $claimReference = is_string($claimRefRaw) ? $claimRefRaw : '';
            $key = self::key($fileName, $claimReference);
            if (!isset($claims[$key])) {
                continue;
            }
            $refValueRaw = $row['ref_value'] ?? '';
            $value = is_string($refValueRaw) ? $refValueRaw : '';
            if ($value !== '' && !in_array($value, $numbers[$key] ?? [], true)) {
                $numbers[$key][] = $value;
            }
        }

        $out = [];
        foreach ($claims as $key => $claim) {
            $parts = [];
            if (isset($accepted[$key])) {
                $parts[] = 'Accepted';
            }
            if (isset($rejected[$key])) {
                $parts[] = 'Rejected';
            }
            $out[$key] = [
                'source' => implode('; ', array_column($claim, 'source')),
                'received' => implode('; ', array_column($claim, 'received')),
                'result' => implode(', ', $parts),
                'payer_numbers' => implode(', ', $numbers[$key] ?? []),
            ];
        }
        return $out;
    }

    /**
     * The key the table looks a claim up by: its file and its own reference.
     */
    public static function key(string $fileName, string $claimReference): string
    {
        return $fileName . "\0" . $claimReference;
    }
}
