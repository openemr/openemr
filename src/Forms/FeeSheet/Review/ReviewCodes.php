<?php

/**
 * Reads billing codes for the fee sheet review: a visit's lines (the justify
 * dialog's current diagnoses, the procedures the Review button offers from past
 * visits) and the most used diagnoses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2013 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\FeeSheet\Review;

use OpenEMR\Common\Database\QueryUtils;

final class ReviewCodes
{
    /**
     * The active billing lines of an encounter, in the order they were added.
     *
     * Lines of a diagnosis code type come back as diagnoses, lines of a code type
     * with fees as procedures; other lines, and lines with no code, are left out. These columns allow NULL,
     * and lines written outside the fee sheet (imports, modules) can leave them
     * NULL: a NULL text column reads as a blank, empty units as 1 (as the fee
     * sheet itself does) and an empty fee as 0. Fee and units stay numbers because
     * the review writes a copied line back into those columns.
     *
     * @return array{diagnoses: list<CodeInfo>, procedures: list<Procedure>}
     */
    public function forEncounter(int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                billing.code,
                billing.code_type,
                billing.code_text,
                COALESCE(billing.fee, 0) AS fee,
                billing.modifier,
                billing.justify,
                COALESCE(billing.units, 1) AS units,
                billing.ndc_info,
                ct.ct_diag,
                ct.ct_fee,
                ct.ct_mod
            FROM billing
            INNER JOIN code_types AS ct ON billing.code_type = ct.ct_key
            WHERE
                billing.encounter = ?
                AND billing.activity > 0
                AND billing.code <> ''
            ORDER BY billing.id
            SQL,
            [$encounter]
        );

        $diagnoses = [];
        $procedures = [];
        foreach ($rows as $row) {
            $code = self::text($row, 'code');
            $codeType = self::text($row, 'code_type');
            $description = self::text($row, 'code_text');
            if (self::text($row, 'ct_diag') === '1') {
                $diagnoses[] = new CodeInfo($code, $codeType, $description);
            } elseif (self::text($row, 'ct_fee') === '1') {
                $modSize = $row['ct_mod'] ?? null;
                $procedures[] = new Procedure(
                    $code,
                    $codeType,
                    $description,
                    self::text($row, 'fee'),
                    self::text($row, 'justify'),
                    self::text($row, 'modifier'),
                    self::text($row, 'units'),
                    is_numeric($modSize) ? (int) $modSize : null,
                    self::text($row, 'ndc_info'),
                );
            }
        }

        return ['diagnoses' => $diagnoses, 'procedures' => $procedures];
    }

    /**
     * The diagnoses billed most often, across all patients, of the active
     * diagnosis code types; lines with no code are left out and a NULL
     * description reads as a blank.
     *
     * @return list<CodeInfo>
     */
    public function mostCommonDiagnoses(int $limit = 10): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                billing.code_type,
                billing.code,
                COALESCE(billing.code_text, '') AS code_text,
                COUNT(billing.code) AS num
            FROM billing
            WHERE
                billing.code_type IN (
                    SELECT code_types.ct_key
                    FROM code_types
                    WHERE code_types.ct_active = 1 AND code_types.ct_diag = 1
                )
                AND billing.code <> ''
            GROUP BY billing.code_type, billing.code, COALESCE(billing.code_text, '')
            ORDER BY num DESC
            LIMIT ?
            SQL,
            [$limit]
        );

        return array_map(
            static fn(array $row): CodeInfo => new CodeInfo(
                self::text($row, 'code'),
                self::text($row, 'code_type'),
                self::text($row, 'code_text'),
                false,
            ),
            $rows
        );
    }

    /**
     * A column as the string the review objects hold: NULL reads as a blank,
     * and the driver may hand back a number for a numeric column.
     *
     * @param array<mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? '';
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }
}
