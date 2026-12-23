<?php

/**
 * Read LBF instances from forms + lbf_data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

class LbfReader
{
    /**
     * @param Queries $sql Database access, or a test fake.
     */
    public function __construct(
        private readonly Queries $sql = new Queries()
    ) {
    }

    /**
     * @return array{pid:int,name:string}|null
     */
    public function patientName(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT pid, fname, lname FROM patient_data WHERE pid = ?",
            [$pid]
        ));
        if ($row === null || Values::rowInt($row, 'pid') <= 0) {
            return null;
        }
        $lname = Values::rowString($row, 'lname');
        $fname = Values::rowString($row, 'fname');
        return [
            'pid' => Values::rowInt($row, 'pid'),
            'name' => trim($lname . ', ' . $fname),
        ];
    }

    /**
     * Sex stored for the patient, or an empty string when it is unknown.
     */
    public function patientSex(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT sex FROM patient_data WHERE pid = ?",
            [$pid]
        ));
        if ($row === null) {
            return '';
        }
        return trim(Values::rowString($row, 'sex'));
    }

    /**
     * @param list<string> $formIds
     * @return list<array{form_id:string,instance_id:int,name:string}>
     */
    public function instancesOnEncounter(int $pid, int $encounter, array $formIds): array
    {
        if ($pid <= 0 || $encounter <= 0 || $formIds === []) {
            return [];
        }
        $safe = [];
        foreach ($formIds as $id) {
            if (!Identifiers::isLayoutId($id)) {
                continue;
            }
            $safe[] = $id;
        }
        if ($safe === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($safe), '?'));
        $bind = array_merge([$pid, $encounter], $safe);
        $rows = $this->sql->fetchRecords(
            "SELECT f.formdir, f.form_id, f.form_name FROM forms f " .
            "WHERE f.pid = ? AND f.encounter = ? AND f.deleted = 0 AND f.formdir IN ($placeholders) " .
            "ORDER BY f.date DESC",
            $bind
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $out[] = [
                'form_id' => Values::rowString($row, 'formdir'),
                'instance_id' => Values::rowInt($row, 'form_id'),
                'name' => Values::rowString($row, 'form_name'),
            ];
        }
        return $out;
    }

    /**
     * @param list<string> $formIds
     * @return list<string>
     */
    public function formdirsForPatient(int $pid, array $formIds): array
    {
        if ($pid <= 0 || $formIds === []) {
            return [];
        }
        $safe = [];
        foreach ($formIds as $id) {
            if (!Identifiers::isLayoutId($id)) {
                continue;
            }
            $safe[] = $id;
        }
        if ($safe === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($safe), '?'));
        $bind = array_merge([$pid], $safe);
        $rows = $this->sql->fetchRecords(
            "SELECT f.formdir FROM forms f " .
            "WHERE f.pid = ? AND f.deleted = 0 AND f.formdir IN ($placeholders) " .
            "ORDER BY f.date DESC, f.form_id DESC",
            $bind
        );
        $out = [];
        $seen = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $dir = Values::rowString($row, 'formdir');
            if ($dir === '' || isset($seen[$dir])) {
                continue;
            }
            $seen[$dir] = true;
            $out[] = $dir;
        }
        return $out;
    }

    /**
     * @return list<array{instance_id:int,encounter:int,date:string,reason:string,form_name:string}>
     */
    public function instancesForPatient(string $formId, int $pid): array
    {
        Identifiers::assertLayoutId($formId);
        $rows = $this->sql->fetchRecords(
            "SELECT f.form_id, f.encounter, f.date, f.form_name, " .
            "fe.date AS encounter_date, fe.reason, fe.sensitivity, fe.pc_catid, " .
            "(SELECT np.user FROM forms np WHERE np.pid = f.pid AND np.encounter = f.encounter " .
            "AND np.formdir = 'newpatient' AND np.deleted = 0 ORDER BY np.id LIMIT 1) AS encounter_user " .
            "FROM forms f " .
            "LEFT JOIN form_encounter fe ON fe.pid = f.pid AND fe.encounter = f.encounter " .
            "WHERE f.formdir = ? AND f.pid = ? AND f.deleted = 0 " .
            "ORDER BY COALESCE(fe.date, f.date) DESC, f.form_id DESC",
            [$formId, $pid]
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $date = Values::rowString($row, 'encounter_date');
            if ($date === '') {
                $date = Values::rowString($row, 'date');
            }
            if (function_exists('oeFormatShortDate') && $date !== '') {
                $formatted = oeFormatShortDate(substr($date, 0, 10));
                if (is_string($formatted) && $formatted !== '') {
                    $date = $formatted;
                }
            }
            $reason = trim(strip_tags(Values::rowString($row, 'reason')));
            if (mb_strlen($reason) > 80) {
                $reason = mb_substr($reason, 0, 77) . '...';
            }
            $out[] = [
                'instance_id' => Values::rowInt($row, 'form_id'),
                'encounter' => Values::rowInt($row, 'encounter'),
                'date' => $date,
                'reason' => $reason,
                'form_name' => Values::rowString($row, 'form_name'),
                'sensitivity' => Values::rowString($row, 'sensitivity'),
                'encounter_user' => Values::rowString($row, 'encounter_user'),
                'pc_catid' => Values::rowInt($row, 'pc_catid'),
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function instanceRow(int $instanceId, string $formDir): ?array
    {
        Identifiers::assertLayoutId($formDir);
        return Values::assocRow($this->sql->querySingleRow(
            "SELECT id, pid, encounter, formdir, form_id, date FROM forms " .
            "WHERE form_id = ? AND formdir = ? AND deleted = 0",
            [$instanceId, $formDir]
        ));
    }

    /**
     * @return array<string, string>
     */
    public function readValues(int $instanceId): array
    {
        $rows = $this->sql->fetchRecords(
            "SELECT field_id, field_value FROM lbf_data WHERE form_id = ? AND field_id != ''",
            [$instanceId]
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $fieldId = Values::rowString($row, 'field_id');
            if ($fieldId === '') {
                continue;
            }
            $out[$fieldId] = Values::rowString($row, 'field_value');
        }
        return $out;
    }

    /**
     * Same rows as readValues(), locked for the rest of this transaction.
     *
     * @return array<string, string>
     */
    public function readValuesForUpdate(int $instanceId): array
    {
        $rows = $this->sql->fetchRecords(
            "SELECT field_id, field_value FROM lbf_data WHERE form_id = ? AND field_id != '' FOR UPDATE",
            [$instanceId]
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $fieldId = Values::rowString($row, 'field_id');
            if ($fieldId === '') {
                continue;
            }
            $out[$fieldId] = Values::rowString($row, 'field_value');
        }

        return $out;
    }

    /**
     * Sensitivity and the encounter's author, or null when the encounter is gone.
     *
     * @return array{sensitivity:string,encounter_user:string,pc_catid:int}|null
     */
    public function encounterPolicy(int $pid, int $encounter): ?array
    {
        if ($pid <= 0 || $encounter <= 0) {
            return null;
        }
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT fe.sensitivity, fe.pc_catid, " .
            "(SELECT np.user FROM forms np WHERE np.pid = fe.pid AND np.encounter = fe.encounter " .
            "AND np.formdir = 'newpatient' AND np.deleted = 0 ORDER BY np.id LIMIT 1) AS encounter_user " .
            "FROM form_encounter fe WHERE fe.pid = ? AND fe.encounter = ?",
            [$pid, $encounter]
        ));
        if ($row === null) {
            return null;
        }

        return [
            'sensitivity' => Values::rowString($row, 'sensitivity'),
            'encounter_user' => Values::rowString($row, 'encounter_user'),
            'pc_catid' => Values::rowInt($row, 'pc_catid'),
        ];
    }

    /**
     * One row per saved form, with the encounter restrictions that hide it.
     *
     * @param list<string> $formIds
     * @return list<array{formdir:string,encounter:int,sensitivity:string,encounter_user:string,pc_catid:int}>
     */
    public function encountersForPatient(int $pid, array $formIds): array
    {
        if ($pid <= 0 || $formIds === []) {
            return [];
        }
        $safe = [];
        foreach ($formIds as $id) {
            if (!Identifiers::isLayoutId($id)) {
                continue;
            }
            $safe[] = $id;
        }
        if ($safe === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($safe), '?'));
        $bind = array_merge([$pid], $safe);
        $rows = $this->sql->fetchRecords(
            "SELECT f.formdir, f.encounter, fe.sensitivity, fe.pc_catid, " .
            "(SELECT np.user FROM forms np WHERE np.pid = f.pid AND np.encounter = f.encounter " .
            "AND np.formdir = 'newpatient' AND np.deleted = 0 ORDER BY np.id LIMIT 1) AS encounter_user " .
            "FROM forms f " .
            "LEFT JOIN form_encounter fe ON fe.pid = f.pid AND fe.encounter = f.encounter " .
            "WHERE f.pid = ? AND f.deleted = 0 AND f.formdir IN ($placeholders) " .
            "ORDER BY f.date DESC, f.form_id DESC",
            $bind
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $dir = Values::rowString($row, 'formdir');
            if ($dir === '') {
                continue;
            }
            $out[] = [
                'formdir' => $dir,
                'encounter' => Values::rowInt($row, 'encounter'),
                'sensitivity' => Values::rowString($row, 'sensitivity'),
                'encounter_user' => Values::rowString($row, 'encounter_user'),
                'pc_catid' => Values::rowInt($row, 'pc_catid'),
            ];
        }
        return $out;
    }

    /**
     * Paragraph text locked for the rest of this transaction.
     * Null means the row is not there. An empty string is a stored blank.
     */
    public function paragraphValueForUpdate(int $instanceId, string $fieldId): ?string
    {
        Identifiers::assertFieldId($fieldId);
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT field_value FROM lbf_data WHERE form_id = ? AND field_id = ? FOR UPDATE",
            [$instanceId, $fieldId]
        ));
        if ($row === null) {
            return null;
        }

        return Values::rowString($row, 'field_value');
    }

    /**
     * True when this encounter row belongs to $pid.
     */
    public function encounterOwnedBy(int $pid, int $encounter): bool
    {
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT encounter FROM form_encounter WHERE pid = ? AND encounter = ?",
            [$pid, $encounter]
        ));
        return $row !== null && Values::rowInt($row, 'encounter') === $encounter;
    }

    /**
     * Lock the forms row so two first-time paragraph writes cannot pass
     * the stale check together. The layout row is missing until the first
     * save, so locking that row does not hold under READ COMMITTED.
     */
    public function lockFormRow(int $instanceId, string $formDir): void
    {
        Identifiers::assertLayoutId($formDir);
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT id FROM forms WHERE form_id = ? AND formdir = ? AND deleted = 0 FOR UPDATE",
            [$instanceId, $formDir]
        ));
        if ($row === null) {
            throw new MissingFormException('The form instance is no longer on file.');
        }
    }

    /**
     * True when an e-sign lock row exists for this id and table.
     */
    public function signatureIsLock(int $tid, string $table): bool
    {
        if ($tid <= 0 || ($table !== 'forms' && $table !== 'form_encounter')) {
            return false;
        }
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT id FROM esign_signatures WHERE tid = ? AND `table` = ? AND is_lock = 1 LIMIT 1",
            [$tid, $table]
        ));

        return $row !== null;
    }
}
