<?php

/**
 * ActiveMedicationListService
 *
 * One row per drug name and dose. A later start replaces an earlier
 * row only when the dose text is the same. A different dose stays.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\OEGlobalsBag;

class ActiveMedicationListService extends BaseService
{
    public const TABLE_NAME = 'lists';

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    /**
     * @param list<array<mixed>> $issues
     * @param list<array<mixed>> $prescriptions
     * @return list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>
     */
    public static function merge(array $issues, array $prescriptions): array
    {
        $out = [];
        /** @var array<string, int> $seen */
        $seen = [];
        /** @var array<int, int> $byPrescriptionId */
        $byPrescriptionId = [];
        foreach ($issues as $row) {
            $title = self::cell($row['title'] ?? null);
            if ($title === '') {
                continue;
            }
            $index = self::keepCurrent($out, $seen, [
                'source' => 'issue',
                'title' => $title,
                'dose' => self::cell($row['drug_dosage_instructions'] ?? null),
                'start' => self::optionalDate($row['begdate'] ?? null),
                'end' => self::optionalDate($row['enddate'] ?? null),
                'comments' => self::cell($row['comments'] ?? null),
            ]);
            $rxId = ValidationUtils::validateInt($row['prescription_id'] ?? null, min: 1);
            if ($rxId !== false) {
                $byPrescriptionId[$rxId] = $index;
            }
        }
        foreach ($prescriptions as $row) {
            $title = self::cell($row['drug'] ?? null);
            if ($title === '') {
                continue;
            }
            $candidate = [
                'source' => 'prescription',
                'title' => $title,
                'dose' => self::prescriptionDose($row),
                'start' => self::optionalDate($row['start_date'] ?? null),
                'end' => self::optionalDate($row['end_date'] ?? null),
                'comments' => self::cell($row['note'] ?? null),
            ];
            $rxId = ValidationUtils::validateInt($row['prescription_id'] ?? $row['id'] ?? null, min: 1);
            if (
                $rxId !== false
                && isset($byPrescriptionId[$rxId])
                && self::nameKey($out[$byPrescriptionId[$rxId]]['title']) === self::nameKey($title)
                && self::linkedDoseMatches($out[$byPrescriptionId[$rxId]]['dose'], $row)
            ) {
                $linkedIndex = $byPrescriptionId[$rxId];
                $oldKey = self::rowKey($out[$linkedIndex]);
                $candKey = self::rowKey($candidate);
                if (self::candidateIsCurrent($candidate, $out[$linkedIndex])) {
                    $out[$linkedIndex] = $candidate;
                    if ($oldKey !== $candKey && ($seen[$oldKey] ?? null) === $linkedIndex) {
                        unset($seen[$oldKey]);
                    }
                }
                if (isset($seen[$candKey]) && $seen[$candKey] !== $linkedIndex) {
                    $otherIndex = $seen[$candKey];
                    if (self::candidateIsCurrent($out[$linkedIndex], $out[$otherIndex])) {
                        $out[$otherIndex] = $out[$linkedIndex];
                    }
                    // Remove redundant slot and reindex $seen and $byPrescriptionId
                    array_splice($out, $linkedIndex, 1);
                    foreach ($seen as $k => $idx) {
                        if ($idx === $linkedIndex) {
                            $seen[$k] = $otherIndex > $linkedIndex ? $otherIndex - 1 : $otherIndex;
                        } elseif ($idx > $linkedIndex) {
                            $seen[$k] = $idx - 1;
                        }
                    }
                    foreach ($byPrescriptionId as $pidKey => $idx) {
                        if ($idx === $linkedIndex) {
                            $byPrescriptionId[$pidKey] = $otherIndex > $linkedIndex ? $otherIndex - 1 : $otherIndex;
                        } elseif ($idx > $linkedIndex) {
                            $byPrescriptionId[$pidKey] = $idx - 1;
                        }
                    }
                } else {
                    $seen[$candKey] = $linkedIndex;
                }
                continue;
            }
            self::keepCurrent($out, $seen, $candidate);
        }
        usort(
            $out,
            static function (array $left, array $right): int {
                $byName = strcmp(self::nameKey($left['title']), self::nameKey($right['title']));
                if ($byName !== 0) {
                    return $byName;
                }

                return strcmp(self::nameKey($left['dose']), self::nameKey($right['dose']));
            }
        );

        return $out;
    }

    /**
     * One row per drug name and dose. A later start replaces an earlier
     * row only when the dose text is the same. A different dose stays.
     *
     * @param list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}> $out
     * @param array<string, int> $seen
     * @param array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string} $row
     */
    private static function keepCurrent(array &$out, array &$seen, array $row): int
    {
        $key = self::rowKey($row);
        if (!isset($seen[$key])) {
            $index = count($out);
            $seen[$key] = $index;
            $out[] = $row;
            return $index;
        }
        $index = $seen[$key];
        if (self::candidateIsCurrent($row, $out[$index])) {
            $out[$index] = $row;
        }
        return $index;
    }

    /**
     * A later start is current when both starts are known. A missing
     * start keeps the row already kept, which is the issue when issues
     * are merged first.
     *
     * @param array{start: ?string} $candidate
     * @param array{start: ?string} $kept
     */
    private static function candidateIsCurrent(array $candidate, array $kept): bool
    {
        $candidateStart = $candidate['start'];
        $keptStart = $kept['start'];
        if ($candidateStart === $keptStart) {
            return false;
        }
        if (!is_string($candidateStart) || !is_string($keptStart)) {
            return false;
        }
        $normalize = static function (string $date): string {
            return strlen($date) === 10 ? $date . ' 00:00:00' : $date;
        };

        return $normalize($candidateStart) > $normalize($keptStart);
    }

    /**
     * Drop inactive issues whose linked prescription is already active with the same dose.
     *
     * Clearing "Add to Medication List" on a prescription marks its generated issue
     * inactive while the prescription itself stays active. Because the generated issue
     * formats its dose differently from the prescription, name-and-dose string matching
     * alone would leave the same regimen on both the active and inactive lists.
     *
     * @param list<array<mixed>> $inactiveIssues
     * @param list<array<mixed>> $activePrescriptions
     * @return list<array<mixed>>
     */
    public static function excludeLinkedIssues(array $inactiveIssues, array $activePrescriptions): array
    {
        if ($inactiveIssues === [] || $activePrescriptions === []) {
            return $inactiveIssues;
        }
        $activeById = [];
        foreach ($activePrescriptions as $rx) {
            $rxId = ValidationUtils::validateInt($rx['prescription_id'] ?? $rx['id'] ?? null, min: 1);
            if ($rxId !== false) {
                $activeById[$rxId] = $rx;
            }
        }
        if ($activeById === []) {
            return $inactiveIssues;
        }
        $out = [];
        foreach ($inactiveIssues as $issue) {
            $rxId = ValidationUtils::validateInt($issue['prescription_id'] ?? null, min: 1);
            if (
                $rxId !== false
                && isset($activeById[$rxId])
                && self::nameKey(self::cell($issue['title'] ?? null)) === self::nameKey(self::cell($activeById[$rxId]['drug'] ?? null))
                && self::linkedDoseMatches(self::cell($issue['drug_dosage_instructions'] ?? null), $activeById[$rxId])
            ) {
                continue;
            }
            $out[] = $issue;
        }
        return $out;
    }

    /**
     * Drop inactive prescriptions whose linked issue is already active with the same dose.
     *
     * @param list<array<mixed>> $inactivePrescriptions
     * @param list<array<mixed>> $activeIssues
     * @return list<array<mixed>>
     */
    public static function excludeLinkedPrescriptions(array $inactivePrescriptions, array $activeIssues): array
    {
        if ($inactivePrescriptions === [] || $activeIssues === []) {
            return $inactivePrescriptions;
        }
        $activeById = [];
        foreach ($activeIssues as $issue) {
            $rxId = ValidationUtils::validateInt($issue['prescription_id'] ?? null, min: 1);
            if ($rxId !== false) {
                $activeById[$rxId][] = $issue;
            }
        }
        if ($activeById === []) {
            return $inactivePrescriptions;
        }
        $out = [];
        foreach ($inactivePrescriptions as $rx) {
            $rxId = ValidationUtils::validateInt($rx['prescription_id'] ?? $rx['id'] ?? null, min: 1);
            $matched = false;
            if ($rxId !== false && isset($activeById[$rxId])) {
                $rxTitle = self::nameKey(self::cell($rx['drug'] ?? null));
                foreach ($activeById[$rxId] as $issue) {
                    if (
                        self::nameKey(self::cell($issue['title'] ?? null)) === $rxTitle
                        && self::linkedDoseMatches(self::cell($issue['drug_dosage_instructions'] ?? null), $rx)
                    ) {
                        $matched = true;
                        break;
                    }
                }
            }
            if (!$matched) {
                $out[] = $rx;
            }
        }
        return $out;
    }

    /**
     * @param list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}> $rows
     * @param list<array{title: string}> $already
     * @return list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>
     */
    public static function excludeListedNames(array $rows, array $already): array
    {
        $seen = [];
        foreach ($already as $row) {
            $title = self::cell($row['title']);
            if ($title === '') {
                continue;
            }
            $seen[self::rowKey($row)] = true;
        }
        $out = [];
        foreach ($rows as $row) {
            $title = self::cell($row['title']);
            if ($title === '' || isset($seen[self::rowKey($row)])) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * activity = 1 and no end date, or an end date today or later.
     * Outcome 1 is resolved and stays off this list. Prescription rows are
     * included only when the caller says the user may see them.
     *
     * @return list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>
     */
    public function getActiveList(int $pid, bool $includePrescriptions = true): array
    {
        $hide = $this->hideUploadedErx() ? 1 : 0;
        $issues = QueryUtils::fetchRecords(
            <<<'SQL'
SELECT
    l.title,
    l.begdate,
    l.enddate,
    l.comments,
    m.drug_dosage_instructions,
    m.prescription_id
FROM lists l
LEFT JOIN lists_medication m ON m.list_id = l.id
WHERE
    l.pid = ? AND l.type = 'medication' AND l.activity = 1
    AND COALESCE(l.outcome, 0) != 1
    AND (? = 0 OR l.erx_uploaded != '1')
    AND (
        l.enddate IS NULL OR l.enddate = '0000-00-00'
        OR l.enddate = '0000-00-00 00:00:00' OR l.enddate > NOW()
    )
ORDER BY l.begdate, l.id
SQL,
            [$pid, $hide]
        );
        $prescriptions = $includePrescriptions ? $this->fetchActivePrescriptions($pid, $hide) : [];

        return self::merge($issues, $prescriptions);
    }

    /**
     * @return list<array<mixed>>
     */
    private function fetchActivePrescriptions(int $pid, int $hide): array
    {
        // A zero id is unset; require > 0 and cast to text so non-numeric option_ids do not match.
        // Inactive list_options rows stay joined so stored values keep their titles.
        return self::translateListTitles(QueryUtils::fetchRecords(
            <<<'SQL'
SELECT
    p.id AS prescription_id,
    p.drug,
    p.dosage,
    p.drug_dosage_instructions,
    p.start_date,
    p.end_date,
    p.note,
    p.size,
    form_opt.title AS form_title,
    interval_opt.title AS interval_title,
    unit_opt.title AS unit_title
FROM prescriptions p
LEFT JOIN list_options AS form_opt
    ON
        form_opt.list_id = 'drug_form'
        AND p.form > 0
        AND form_opt.option_id = CAST(p.form AS CHAR)
LEFT JOIN list_options AS interval_opt
    ON
        interval_opt.list_id = 'drug_interval'
        AND p.`interval` > 0
        AND interval_opt.option_id = CAST(p.`interval` AS CHAR)
LEFT JOIN list_options AS unit_opt
    ON
        unit_opt.list_id = 'drug_units'
        AND p.unit > 0
        AND unit_opt.option_id = CAST(p.unit AS CHAR)
WHERE
    p.patient_id = ?
    AND p.active = '1'
    AND (? = 0 OR p.erx_uploaded != '1')
    AND (
        p.end_date IS NULL
        OR p.end_date = '0000-00-00'
        OR p.end_date = '0000-00-00 00:00:00'
        OR p.end_date >= CURDATE()
    )
ORDER BY p.start_date, p.id
SQL,
            [$pid, $hide]
        ));
    }

    /**
     * Stopped, a missing or zero activity flag, or an end date that is not still in the future.
     * Skips a name and dose already on the active list. A NULL lists.activity is not
     * active, and it is not excluded by a bare inequality, so it is counted
     * here.
     *
     * @param list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>|null $active
     * @return list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>
     */
    public function getInactiveList(int $pid, ?array $active = null, bool $includePrescriptions = true): array
    {
        $hide = $this->hideUploadedErx() ? 1 : 0;
        $issues = QueryUtils::fetchRecords(
            <<<'SQL'
SELECT
    l.title,
    l.begdate,
    l.enddate,
    l.comments,
    m.drug_dosage_instructions,
    m.prescription_id
FROM lists l
LEFT JOIN lists_medication m ON m.list_id = l.id
WHERE
    l.pid = ? AND l.type = 'medication'
    AND (? = 0 OR l.erx_uploaded != '1')
    AND (
        COALESCE(l.activity, 0) != 1
        OR COALESCE(l.outcome, 0) = 1
        OR (
            l.enddate IS NOT NULL AND l.enddate != '0000-00-00'
            AND l.enddate != '0000-00-00 00:00:00' AND l.enddate <= NOW()
        )
    )
ORDER BY l.begdate, l.id
SQL,
            [$pid, $hide]
        );
        $prescriptions = [];
        if ($includePrescriptions) {
            $prescriptions = self::translateListTitles(QueryUtils::fetchRecords(
                <<<'SQL'
SELECT
    p.id AS prescription_id,
    p.drug,
    p.dosage,
    p.drug_dosage_instructions,
    p.start_date,
    p.end_date,
    p.note,
    p.size,
    form_opt.title AS form_title,
    interval_opt.title AS interval_title,
    unit_opt.title AS unit_title
FROM prescriptions p
LEFT JOIN list_options AS form_opt
    ON
        form_opt.list_id = 'drug_form'
        AND p.form > 0
        AND form_opt.option_id = CAST(p.form AS CHAR)
LEFT JOIN list_options AS interval_opt
    ON
        interval_opt.list_id = 'drug_interval'
        AND p.`interval` > 0
        AND interval_opt.option_id = CAST(p.`interval` AS CHAR)
LEFT JOIN list_options AS unit_opt
    ON
        unit_opt.list_id = 'drug_units'
        AND p.unit > 0
        AND unit_opt.option_id = CAST(p.unit AS CHAR)
WHERE
    p.patient_id = ?
    AND (? = 0 OR p.erx_uploaded != '1')
    AND (
        p.active != '1'
        OR (
            p.end_date IS NOT NULL
            AND p.end_date != '0000-00-00'
            AND p.end_date != '0000-00-00 00:00:00'
            AND p.end_date < CURDATE()
        )
    )
ORDER BY p.start_date, p.id
SQL,
                [$pid, $hide]
            ));
            foreach ($issues as $issue) {
                if (ValidationUtils::validateInt($issue['prescription_id'] ?? null, min: 1) !== false) {
                    $issues = self::excludeLinkedIssues($issues, $this->fetchActivePrescriptions($pid, $hide));
                    break;
                }
            }
        }
        $merged = self::merge($issues, $prescriptions);

        return self::excludeListedNames($merged, $active ?? $this->getActiveList($pid, $includePrescriptions));
    }

    /**
     * Trim a cell. Non-strings become an empty string.
     */
    private static function cell(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Dose line for one prescription.
     *
     * Free-text instructions stay as written. Otherwise the line uses the
     * dosage, the form, the interval, and the strength.
     *
     * @param array<mixed> $row
     */
    private static function prescriptionDose(array $row): string
    {
        $dosage = self::cell($row['dosage'] ?? null);
        $instructions = self::cell($row['drug_dosage_instructions'] ?? null);
        if ($instructions !== '') {
            return self::joinParts([$dosage, $instructions, self::strength($row)]);
        }

        return self::joinParts([
            $dosage,
            self::cell($row['form_title'] ?? null),
            self::cell($row['interval_title'] ?? null),
            self::strength($row),
        ]);
    }

    /**
     * Whether a linked issue still describes this prescription's dose.
     *
     * The prescription writer stores "<size><unit>\t\t<dosage>" on the
     * issue it creates. A later prescription with the same drug name can
     * overwrite that text while the issue keeps the first prescription's
     * link, so the link alone does not prove the two rows are one regimen.
     * Text without the writer's separator was edited by hand and has to
     * match the prescription's dose line.
     *
     * @param array<mixed> $row
     */
    private static function linkedDoseMatches(string $issueDose, array $row): bool
    {
        $parts = explode("\t\t", $issueDose, 2);
        if (count($parts) === 2) {
            return self::compact($parts[0]) === self::compact(self::strength($row));
        }

        return self::compact($issueDose) === self::compact(self::prescriptionDose($row));
    }

    private static function compact(string $text): string
    {
        return mb_strtolower(Preg::replace('/\s+/u', '', $text), 'UTF-8');
    }

    /**
     * Strength is the size plus the unit title.
     *
     * @param array<mixed> $row
     */
    private static function strength(array $row): string
    {
        $size = $row['size'] ?? null;
        $text = '';
        if (is_int($size) || is_float($size)) {
            if ($size > 0) {
                $text = (string) $size;
            }
        } elseif (is_string($size)) {
            $trimmed = trim($size);
            if (self::positiveSize($trimmed)) {
                $text = $trimmed;
            }
        }
        if ($text === '') {
            return '';
        }

        return self::joinParts([
            $text,
            self::cell($row['unit_title'] ?? null),
        ]);
    }

    /**
     * A positive number, including a comma decimal or a combination strength
     * separated by a slash, a colon, or a hyphen.
     */
    private static function positiveSize(string $trimmed): bool
    {
        if ($trimmed === '') {
            return false;
        }
        if (self::positiveNumber($trimmed)) {
            return true;
        }
        foreach (['/', ':', '-'] as $separator) {
            if (!str_contains($trimmed, $separator)) {
                continue;
            }
            $parts = explode($separator, $trimmed);
            if (count($parts) < 2) {
                continue;
            }
            $valid = true;
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '' || !self::positiveNumber($part)) {
                    $valid = false;
                    break;
                }
            }
            if ($valid) {
                return true;
            }
        }

        return false;
    }

    /**
     * Positive numeric strength, accepting a comma decimal or one trailing percent.
     */
    private static function positiveNumber(string $value): bool
    {
        $value = trim($value);
        if (str_ends_with($value, '%')) {
            $value = trim(substr($value, 0, -1));
            if ($value === '' || str_contains($value, '%')) {
                return false;
            }
        }
        if (is_numeric($value)) {
            return (float) $value > 0;
        }
        if (Preg::match('/^\d*,\d+$/', $value) === 1) {
            return (float) str_replace(',', '.', $value) > 0;
        }

        return false;
    }

    /**
     * Join the non-empty parts of a dose with single spaces.
     *
     * @param list<string> $parts
     */
    private static function joinParts(array $parts): string
    {
        $kept = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $kept[] = $part;
            }
        }

        return implode(' ', $kept);
    }

    /**
     * Translate the list titles the dose line prints.
     *
     * @param list<array<mixed>> $rows
     * @return list<array<mixed>>
     */
    private static function translateListTitles(array $rows): array
    {
        foreach ($rows as $index => $row) {
            foreach (['form_title', 'interval_title', 'unit_title'] as $column) {
                $title = self::cell($row[$column] ?? null);
                $row[$column] = $title === '' ? '' : xl_list_label($title);
            }
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * Partition rows tagged with an is_active column into active and inactive lists.
     *
     * @param list<array<mixed>> $rows
     * @return array{active: list<array<mixed>>, inactive: list<array<mixed>>}
     */
    public static function partitionByActive(array $rows): array
    {
        $active = [];
        $inactive = [];
        foreach ($rows as $row) {
            if (($row['is_active'] ?? 0) == 1) {
                $active[] = $row;
            } else {
                $inactive[] = $row;
            }
        }

        return [
            'active' => $active,
            'inactive' => $inactive,
        ];
    }

    /**
     * Read both active and inactive medication lists using a single query per table
     * so each table is read consistently without relying on transaction isolation or
     * starting nested transactions.
     *
     * @return array{active: list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>, inactive: list<array{source: string, title: string, dose: string, start: ?string, end: ?string, comments: string}>}
     */
    public function getListsSnapshot(int $pid, bool $includePrescriptions = true): array
    {
        $hide = $this->hideUploadedErx() ? 1 : 0;
        $issueRows = QueryUtils::fetchRecords(
            <<<'SQL'
SELECT
    l.title,
    l.begdate,
    l.enddate,
    l.comments,
    m.drug_dosage_instructions,
    m.prescription_id,
    CASE
        WHEN
            l.activity = 1
            AND COALESCE(l.outcome, 0) != 1
            AND (
                l.enddate IS NULL OR l.enddate = '0000-00-00'
                OR l.enddate = '0000-00-00 00:00:00' OR l.enddate > NOW()
            )
            THEN 1
        ELSE 0
    END AS is_active
FROM lists l
LEFT JOIN lists_medication m ON m.list_id = l.id
WHERE
    l.pid = ? AND l.type = 'medication'
    AND (? = 0 OR l.erx_uploaded != '1')
ORDER BY l.begdate, l.id
SQL,
            [$pid, $hide]
        );
        $partitionedIssues = self::partitionByActive($issueRows);

        $activePrescriptions = [];
        $inactivePrescriptions = [];
        if ($includePrescriptions) {
            $rxRows = self::translateListTitles(QueryUtils::fetchRecords(
                <<<'SQL'
SELECT
    p.id AS prescription_id,
    p.drug,
    p.dosage,
    p.drug_dosage_instructions,
    p.start_date,
    p.end_date,
    p.note,
    p.size,
    form_opt.title AS form_title,
    interval_opt.title AS interval_title,
    unit_opt.title AS unit_title,
    CASE
        WHEN
            p.active = '1'
            AND (
                p.end_date IS NULL
                OR p.end_date = '0000-00-00'
                OR p.end_date = '0000-00-00 00:00:00'
                OR p.end_date >= CURDATE()
            )
            THEN 1
        ELSE 0
    END AS is_active
FROM prescriptions p
LEFT JOIN list_options AS form_opt
    ON
        form_opt.list_id = 'drug_form'
        AND p.form > 0
        AND form_opt.option_id = CAST(p.form AS CHAR)
LEFT JOIN list_options AS interval_opt
    ON
        interval_opt.list_id = 'drug_interval'
        AND p.`interval` > 0
        AND interval_opt.option_id = CAST(p.`interval` AS CHAR)
LEFT JOIN list_options AS unit_opt
    ON
        unit_opt.list_id = 'drug_units'
        AND p.unit > 0
        AND unit_opt.option_id = CAST(p.unit AS CHAR)
WHERE
    p.patient_id = ?
    AND (? = 0 OR p.erx_uploaded != '1')
ORDER BY p.start_date, p.id
SQL,
                [$pid, $hide]
            ));
            $partitionedRx = self::partitionByActive($rxRows);
            $activePrescriptions = $partitionedRx['active'];
            $inactivePrescriptions = $partitionedRx['inactive'];
        }

        $active = self::merge($partitionedIssues['active'], $activePrescriptions);
        $inactiveIssues = self::excludeLinkedIssues($partitionedIssues['inactive'], $activePrescriptions);
        $inactivePrescriptions = self::excludeLinkedPrescriptions($inactivePrescriptions, $partitionedIssues['active']);
        $inactive = self::excludeListedNames(
            self::merge($inactiveIssues, $inactivePrescriptions),
            $active
        );

        return [
            'active' => $active,
            'inactive' => $inactive,
        ];
    }

    /**
     * True when Globals hide uploaded eRx medications.
     */
    private function hideUploadedErx(): bool
    {
        $g = OEGlobalsBag::getInstance();
        return $g->getBoolean('erx_enable') && $g->getBoolean('erx_medication_display');
    }

    /**
     * Case-fold a drug name for de-dupe.
     */
    private static function nameKey(string $title): string
    {
        $pattern = mb_check_encoding($title, 'UTF-8') ? '/\s+/u' : '/\s+/';
        return mb_strtoupper(trim(Preg::replace($pattern, ' ', $title)), 'UTF-8');
    }

    /**
     * Active rows collapse only when both the name and the dose match.
     *
     * @param array{title?: string, dose?: string} $row
     */
    private static function rowKey(array $row): string
    {
        $name = self::nameKey(self::cell($row['title'] ?? null));
        $dose = self::nameKey(self::cell($row['dose'] ?? null));

        return strlen($name) . ':' . $name . "\n" . strlen($dose) . ':' . $dose;
    }

    /**
     * Prefer a query pid over the session pid. Either must be a positive integer.
     *
     * Rejects decimals and scientific notation so '7.5' and '1e3' do not
     * steal the session pid.
     */
    public static function requestedPatientId(mixed $queryPid, mixed $sessionPid): int
    {
        foreach ([$queryPid, $sessionPid] as $candidate) {
            $id = ValidationUtils::validateInt($candidate, min: 1);
            if ($id !== false) {
                return $id;
            }
        }

        return 0;
    }

    /**
     * Patient id for the print page.
     *
     * The print page uses the open chart. A query pid is only a
     * consistency check, and a request with no open chart does not
     * take a patient id from the address bar.
     */
    public static function printPatientId(mixed $queryPid, mixed $sessionPid): int
    {
        $session = self::requestedPatientId(null, $sessionPid);
        if ($session < 1) {
            return 0;
        }
        $query = self::requestedPatientId($queryPid, 0);
        if ($query > 0 && $query !== $session) {
            return 0;
        }

        return $session;
    }

    /**
     * Display name from the patient row columns the print page already loads.
     *
     * @param array<string, mixed> $patient
     */
    public static function patientName(array $patient): string
    {
        $parts = [];
        foreach (['title', 'fname', 'mname', 'lname'] as $column) {
            $part = $patient[$column] ?? '';
            if (is_string($part) && trim($part) !== '') {
                $parts[] = trim($part);
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Format a stored medication date. A null date and a non-string result are blank.
     *
     * @param callable(string): mixed $formatter
     */
    public static function formatListDate(?string $value, callable $formatter): string
    {
        if ($value === null) {
            return '';
        }
        $formatted = $formatter($value);

        return is_string($formatted) ? $formatted : '';
    }

    /**
     * Keep a real calendar date, otherwise null.
     */
    private static function optionalDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            return null;
        }
        $s = trim($value);
        if ($s === '' || str_starts_with($s, '0000-00-00')) {
            return null;
        }
        if (
            Preg::match(
                '/^(\d{4})-(\d{2})-(\d{2})(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D',
                $s,
                $m
            ) !== 1
            || !isset($m[1], $m[2], $m[3])
        ) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $s;
    }
}
