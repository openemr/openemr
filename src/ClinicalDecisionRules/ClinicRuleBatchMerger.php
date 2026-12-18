<?php

/**
 * Combines the results of the patient batches of a clinical decision rule report.
 *
 * test_rules_clinic_batch_method() runs the rules over batches of patients and has to add the
 * counts of every batch to the ones of the batches before it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules;

final class ClinicRuleBatchMerger
{
    /**
     * Add the counts of the next batch to the results of the batches before it.
     *
     * A sub row (is_sub; main rows may not have the key at all) belongs to the main row above it, so only the target count is added for it and
     * its percentage uses the filter and exclusion counts of that main row.
     *
     * @param array<array-key, array{is_sub?: mixed, total_patients: int, excluded: int, pass_filter: int, pass_target: int, percentage: string, initial_population?: int, exception?: int, ...}> $combined results of the batches so far, [] before the first batch
     * @param array<array-key, array{is_sub?: mixed, total_patients: int, excluded: int, pass_filter: int, pass_target: int, percentage: string, initial_population?: int, exception?: int, ...}> $batch results of the next batch
     * @param callable(int, int, int): string $percentage calculate_percentage()
     * @return array<array-key, array{is_sub?: mixed, total_patients: int, excluded: int, pass_filter: int, pass_target: int, percentage: string, initial_population?: int, exception?: int, ...}>
     */
    public static function merge(array $combined, array $batch, callable $percentage): array
    {
        if ($combined === []) {
            return $batch;
        }

        $passFilter = 0;
        $excluded = 0;
        foreach ($batch as $key => $row) {
            if (!isset($combined[$key])) {
                $combined[$key] = $row;
                continue;
            }
            if (!($row['is_sub'] ?? false)) {
                $combined[$key]['total_patients'] += $row['total_patients'];
                $combined[$key]['excluded'] += $row['excluded'];
                $combined[$key]['pass_filter'] += $row['pass_filter'];
                // CQM rows also carry the initial population and the exceptions; the report shows the population as its patient total.
                foreach (['initial_population', 'exception'] as $counter) {
                    if (isset($row[$counter])) {
                        $combined[$key][$counter] = ($combined[$key][$counter] ?? 0) + $row[$counter];
                    }
                }
                $passFilter = $combined[$key]['pass_filter'];
                $excluded = $combined[$key]['excluded'];
            }
            $combined[$key]['pass_target'] += $row['pass_target'];
            $combined[$key]['percentage'] = $percentage($passFilter, $excluded, $combined[$key]['pass_target']);
        }

        return $combined;
    }

    /**
     * The patient count of the last main row, which the report shows as its progress.
     *
     * @param array<array-key, array{is_sub?: mixed, total_patients: int, ...}> $combined
     */
    public static function lastTotalPatients(array $combined): ?int
    {
        $total = null;
        foreach ($combined as $row) {
            if (!($row['is_sub'] ?? false)) {
                $total = $row['total_patients'];
            }
        }

        return $total;
    }
}
