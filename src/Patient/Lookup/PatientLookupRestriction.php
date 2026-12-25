<?php

/**
 * Which patients a live patient search may show the user, under the "Restrict patients by
 * facility" settings (pt_restrict_field, pt_restrict_admin, pt_restrict_by_id). A user sees
 * the patients whose restriction field holds the user's facility, or is empty. The rule is
 * the legacy patient searches' (library/patient.inc.php): an ID search is restricted only
 * when pt_restrict_by_id is on, and the admin user is not restricted unless
 * pt_restrict_admin is on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

use Composer\Pcre\Preg;
use OpenEMR\Services\PatientFinder\PatientFinderSearchMode;

final readonly class PatientLookupRestriction
{
    /** A patient_data column name. */
    private const COLUMN = '/^[A-Za-z0-9_]+$/';

    /**
     * @param ?string $column the patient_data column, or null for no restriction
     */
    private function __construct(
        private ?string $column,
        private string $username,
        private bool $byId,
    ) {
        if ($column !== null && !Preg::isMatch(self::COLUMN, $column)) {
            throw new \DomainException('The patient restriction field is not a column name');
        }
    }

    public static function none(): self
    {
        return new self(null, '', false);
    }

    /**
     * The restriction for a user under the facility settings.
     *
     * @param string $field the pt_restrict_field setting, '' for none
     * @param callable(string): string $escapeColumn checks the field is a patient_data column
     *        and returns its name, backticks allowed (escape_sql_column_name)
     */
    public static function fromSettings(
        string $field,
        bool $restrictAdmin,
        bool $byId,
        string $username,
        callable $escapeColumn,
    ): self {
        if ($field === '' || ($username === 'admin' && !$restrictAdmin)) {
            return self::none();
        }
        return new self(trim($escapeColumn($field), '`'), $username, $byId);
    }

    /**
     * The WHERE clause and its bind values for one search, or null when it is not restricted.
     *
     * @return array{0: string, 1: list<string>}|null
     */
    public function clauseFor(PatientFinderSearchMode $mode): ?array
    {
        if ($this->column === null || ($mode === PatientFinderSearchMode::ExternalId && !$this->byId)) {
            return null;
        }
        $column = 'patient_data.`' . $this->column . '`';
        return [
            '( ' . $column . ' = ( SELECT facility_id FROM users WHERE username = ? ) OR ' . $column . " = '' )",
            [$this->username],
        ];
    }
}
