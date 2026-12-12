<?php

/**
 * Form labels shared by the generated patient report and its search options.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PatientReportFormTitles
{
    /** @var array<string, array{name: string, nickname: string}|null> */
    private array $forms;

    /** @param list<array<mixed>> $rows */
    public function __construct(array $rows)
    {
        $forms = [];
        foreach ($rows as $row) {
            $directory = $row['directory'] ?? null;
            // The questionnaire launcher shares its directory with every questionnaire.
            if (!is_string($directory) || $directory === '' || $directory === 'questionnaire_assessments') {
                continue;
            }
            // A directory with multiple registrations cannot identify a single form.
            $forms[$directory] = array_key_exists($directory, $forms) ? null : [
                'name' => is_string($row['name'] ?? null) ? trim($row['name']) : '',
                'nickname' => is_string($row['nickname'] ?? null) ? trim($row['nickname']) : '',
            ];
        }
        $this->forms = $forms;
    }

    public static function fromRegistry(): self
    {
        return new self(QueryUtils::fetchRecords(<<<'SQL'
            SELECT
                directory,
                name,
                nickname
            FROM registry
            WHERE
                state = 1
                AND patient_encounter = 1
                AND form_foreign_id IS NULL
            SQL));
    }

    public function title(mixed $directory, mixed $storedName): string
    {
        if (!is_string($storedName)) {
            return '';
        }
        $form = is_string($directory) ? ($this->forms[$directory] ?? null) : null;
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
