<?php

/**
 * Form labels shared by the generated patient report and its search options.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

final readonly class PatientReportFormTitles
{
    /** @var array<string, array{name: string, nickname: string}|null> */
    private array $forms;

    /** @param list<array{directory: string, name?: string, nickname?: string}> $rows */
    public function __construct(array $rows)
    {
        $forms = [];
        foreach ($rows as $row) {
            $directory = $row['directory'];
            // The questionnaire launcher shares its directory with every questionnaire.
            if ($directory === '' || $directory === 'questionnaire_assessments') {
                continue;
            }
            // A directory with multiple registrations cannot identify a single form.
            $forms[$directory] = array_key_exists($directory, $forms) ? null : [
                'name' => trim($row['name'] ?? ''),
                'nickname' => trim($row['nickname'] ?? ''),
            ];
        }
        $this->forms = $forms;
    }

    public static function fromRegistry(): self
    {
        try {
            // Historical reports also include forms that have since been disabled.
            $rows = QueryUtils::fetchRecords(<<<'SQL'
                SELECT
                    directory,
                    name,
                    nickname
                FROM registry
                WHERE
                    patient_encounter = 1
                    AND form_foreign_id IS NULL
                SQL);
        } catch (SqlQueryException) {
            // Nicknames are optional. Render the report with its usual fallback labels.
            return new self([]);
        }
        $forms = [];
        foreach ($rows as $row) {
            if (!is_string($row['directory'] ?? null)) {
                continue;
            }
            $forms[] = [
                'directory' => $row['directory'],
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
                'nickname' => is_string($row['nickname'] ?? null) ? $row['nickname'] : '',
            ];
        }
        return new self($forms);
    }

    public function title(string $directory, ?string $storedName): string
    {
        if ($storedName === null) {
            return '';
        }
        $form = $this->forms[$directory] ?? null;
        $encounter = $directory === 'newpatient' && $storedName === 'New Patient Encounter';
        if ($form !== null && $form['nickname'] !== '' && $form['nickname'] !== '0') {
            // Only replace standard labels. A stored title can include order details or a custom visit name.
            $name = $form['name'];
            $matchesName = $name !== '' && ($storedName === $name || $storedName === $name . ' Form');
            // The billing form saves its standard title without the registry's HCFA suffix.
            $billingAlias = $directory === 'misc_billing_options'
                && $name === 'Misc Billing Options HCFA'
                && $storedName === 'Misc Billing Options';
            if ($encounter || $storedName === $directory || $matchesName || $billingAlias) {
                return xl_form_title($form['nickname']);
            }
        }
        if ($encounter) {
            return xl('Encounter');
        }
        return xl_form_title($storedName);
    }
}
