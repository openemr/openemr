<?php

/**
 * Merge and de-dupe for the active medication list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

if (!defined('OPENEMR_STATIC_ANALYSIS')) {
    define('OPENEMR_STATIC_ANALYSIS', true);
}

use OpenEMR\Services\ActiveMedicationListService;
use OpenEMR\Services\ActiveMedicationPrintPage;
use OpenEMR\Services\ActiveMedicationSectionView;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

final class ActiveMedicationListServiceTest extends TestCase
{
    /**
     * A different dose of the same drug stays on its own row.
     */
    public function testMergeKeepsADifferentDoseOfTheSameDrug(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Lisinopril',
                    'drug_dosage_instructions' => '10 mg daily',
                    'begdate' => '2024-01-15',
                    'comments' => 'BP',
                ],
            ],
            [
                [
                    'drug' => 'lisinopril',
                    'dosage' => '10mg',
                    'drug_dosage_instructions' => '',
                    'start_date' => '2024-01-01',
                ],
                [
                    'drug' => 'Metformin',
                    'dosage' => '500 mg',
                    'drug_dosage_instructions' => 'BID',
                    'start_date' => '2025-06-01',
                ],
            ]
        );
        $this->assertCount(3, $rows);
        $this->assertSame('issue', $rows[0]['source']);
        $this->assertSame('Lisinopril', $rows[0]['title']);
        $this->assertSame('10 mg daily', $rows[0]['dose']);
        $this->assertSame('2024-01-15', $rows[0]['start']);
        $this->assertNull($rows[0]['end']);
        $this->assertSame('BP', $rows[0]['comments']);
        $this->assertSame('prescription', $rows[1]['source']);
        $this->assertSame('10mg', $rows[1]['dose']);
        $this->assertSame('prescription', $rows[2]['source']);
        $this->assertSame('Metformin', $rows[2]['title']);
        $this->assertSame('500 mg BID', $rows[2]['dose']);
        $this->assertNull($rows[2]['end']);
    }

    /**
     * Empty titles and 0000-00-00 dates are not printable rows.
     */
    public function testMergeSkipsEmptyTitlesAndZeroDates(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                ['title' => '  ', 'begdate' => '2024-01-01'],
                ['title' => 'Aspirin', 'begdate' => '0000-00-00', 'comments' => ''],
            ],
            [
                ['drug' => '', 'start_date' => '2024-01-01'],
            ]
        );
        $this->assertCount(1, $rows);
        $this->assertSame('Aspirin', $rows[0]['title']);
        $this->assertNull($rows[0]['start']);
        $this->assertNull($rows[0]['end']);
    }

    /**
     * Each row keeps the end date it was given.
     */
    public function testMergeCopiesEndDates(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Atenolol',
                    'begdate' => '2023-03-01',
                    'enddate' => '2025-12-01',
                    'comments' => 'stopped',
                ],
            ],
            [
                [
                    'drug' => 'Old statin',
                    'dosage' => '20 mg',
                    'start_date' => '2020-01-01',
                    'end_date' => '2021-01-01',
                ],
            ]
        );
        $this->assertCount(2, $rows);
        $this->assertSame('2025-12-01', $rows[0]['end']);
        $this->assertSame('2021-01-01', $rows[1]['end']);
    }

    /**
     * A listed name and dose drops that pair, ignoring case.
     * An active row with no dose drops only the empty-dose prescription.
     */
    public function testExcludeListedNamesIsCaseInsensitive(): void
    {
        $inactive = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'lisinopril',
                    'start_date' => '2020-01-01',
                    'end_date' => '2021-01-01',
                ],
                [
                    'drug' => 'Old statin',
                    'start_date' => '2020-01-01',
                    'end_date' => '2021-01-01',
                ],
            ]
        );
        $active = [
            ['title' => 'Lisinopril'],
        ];
        $rows = ActiveMedicationListService::excludeListedNames($inactive, $active);
        $this->assertCount(1, $rows);
        $this->assertSame('Old statin', $rows[0]['title']);
    }

    /**
     * Impossible calendar dates become null instead of a fake start or end.
     */
    public function testMergeDropsImpossibleCalendarDates(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Aspirin',
                    'begdate' => '2026-02-31',
                    'enddate' => '2026-13-01',
                ],
            ],
            []
        );
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['start']);
        $this->assertNull($rows[0]['end']);
    }

    /**
     * A valid date prefix with trailing junk is not a date.
     */
    public function testMergeRejectsTrailingJunkOnDates(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Metformin',
                    'begdate' => '2026-02-28-invalid',
                    'enddate' => '2026-02-28 08:15:00',
                ],
            ],
            []
        );
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['start']);
        $this->assertSame('2026-02-28 08:15:00', $rows[0]['end']);
    }

    /**
     * A positive query pid wins. A decimal or scientific string does not.
     */
    public function testRequestedPatientIdPrefersTheQueryPid(): void
    {
        $this->assertSame(7, ActiveMedicationListService::requestedPatientId('7', '99'));
        $this->assertSame(7, ActiveMedicationListService::requestedPatientId(7, 99));
        $this->assertSame(99, ActiveMedicationListService::requestedPatientId(null, '99'));
        $this->assertSame(99, ActiveMedicationListService::requestedPatientId('7.5', '99'));
        $this->assertSame(99, ActiveMedicationListService::requestedPatientId('1e3', 99));
        $this->assertSame(0, ActiveMedicationListService::requestedPatientId('0', 'nope'));
    }

    /**
     * Print uses the session chart when one exists; otherwise a validated query pid.
     */
    public function testPrintPatientIdStaysOnTheSessionChart(): void
    {
        $this->assertSame(7, ActiveMedicationListService::printPatientId('7', '7'));
        $this->assertSame(7, ActiveMedicationListService::printPatientId(null, '7'));
        $this->assertSame(0, ActiveMedicationListService::printPatientId('99', '7'));
        $this->assertSame(7, ActiveMedicationListService::printPatientId('7.5', '7'));
        $this->assertSame(0, ActiveMedicationListService::printPatientId('7', '0'));
        $this->assertSame(0, ActiveMedicationListService::printPatientId(null, '0'));
        $this->assertSame(0, ActiveMedicationListService::printPatientId('7.5', '0'));
    }

    /**
     * A newline inside a name is not the same row as a newline inside a dose.
     */
    public function testMergeKeepsANewlineInsideTheName(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                ['title' => "A\nB", 'drug_dosage_instructions' => 'C', 'begdate' => '2024-01-01'],
            ],
            [
                ['drug' => 'A', 'dosage' => "B\nC", 'start_date' => '2024-02-01'],
            ]
        );
        $this->assertCount(2, $rows);
        $bySource = [];
        foreach ($rows as $row) {
            $bySource[$row['source']] = $row;
        }
        $this->assertSame("A\nB", $bySource['issue']['title']);
        $this->assertSame('C', $bySource['issue']['dose']);
        $this->assertSame('A', $bySource['prescription']['title']);
        $this->assertSame("B\nC", $bySource['prescription']['dose']);
    }

    /**
     * The same name collapses only when the dose matches. A different dose stays.
     */
    public function testMergeCollapsesOnlyWhenTheNameAndDoseMatch(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                ['title' => 'Aspirin', 'begdate' => '2024-01-01'],
                ['title' => 'aspirin', 'begdate' => '2024-02-01'],
                ['title' => 12],
            ],
            [
                ['drug' => 'Aspirin', 'dosage' => '81 mg'],
                ['drug' => '  ', 'dosage' => 'skip'],
            ]
        );
        $this->assertCount(2, $rows);
        $this->assertSame('issue', $rows[0]['source']);
        $this->assertSame('aspirin', $rows[0]['title']);
        $this->assertSame('2024-02-01', $rows[0]['start']);
        $this->assertSame('', $rows[0]['dose']);
        $this->assertSame('prescription', $rows[1]['source']);
        $this->assertSame('81 mg', $rows[1]['dose']);
    }

    /**
     * Each Lisinopril dose stays, including the later issue and the prescription.
     */
    public function testMergeKeepsEachLisinoprilDose(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Lisinopril',
                    'drug_dosage_instructions' => '5 mg daily',
                    'begdate' => '2024-01-01',
                ],
                [
                    'title' => 'Lisinopril',
                    'drug_dosage_instructions' => '10 mg daily',
                    'begdate' => '2026-03-01',
                ],
            ],
            [
                [
                    'drug' => 'Lisinopril',
                    'dosage' => '20 mg',
                    'start_date' => '2025-06-01',
                ],
            ]
        );
        $this->assertCount(3, $rows);
        $this->assertSame('10 mg daily', $rows[0]['dose']);
        $this->assertSame('2026-03-01', $rows[0]['start']);
        $this->assertSame('20 mg', $rows[1]['dose']);
        $this->assertSame('5 mg daily', $rows[2]['dose']);
        $this->assertSame('2024-01-01', $rows[2]['start']);
    }

    /**
     * A newer prescription stays beside the issue when the doses differ.
     */
    public function testMergeKeepsTheIssueAndTheLaterPrescription(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Metformin',
                    'drug_dosage_instructions' => '500 mg daily',
                    'begdate' => '2024-01-01',
                ],
            ],
            [
                [
                    'drug' => 'Metformin',
                    'dosage' => '1000 mg',
                    'start_date' => '2026-04-01',
                ],
            ]
        );
        $this->assertCount(2, $rows);
        $this->assertSame('prescription', $rows[0]['source']);
        $this->assertSame('1000 mg', $rows[0]['dose']);
        $this->assertSame('2026-04-01', $rows[0]['start']);
        $this->assertSame('issue', $rows[1]['source']);
        $this->assertSame('500 mg daily', $rows[1]['dose']);
    }

    public function testMergeKeepsTheIssueWhenThePrescriptionIsMidnightTheSameDay(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Metformin',
                    'drug_dosage_instructions' => '500 mg daily',
                    'begdate' => '2024-01-01',
                    'comments' => 'from the chart',
                ],
            ],
            [
                [
                    'drug' => 'Metformin',
                    'drug_dosage_instructions' => '500 mg daily',
                    'start_date' => '2024-01-01 00:00:00',
                    'note' => 'from the prescription',
                ],
            ]
        );
        $this->assertCount(1, $rows);
        $this->assertSame('issue', $rows[0]['source']);
        $this->assertSame('from the chart', $rows[0]['comments']);
        $this->assertSame('2024-01-01', $rows[0]['start']);
    }

    /**
     * A prescription dose can be only the strength or only the instructions.
     */
    public function testMergeKeepsASingleDosePart(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                ['drug' => 'Metformin', 'dosage' => '500 mg', 'drug_dosage_instructions' => ''],
            ]
        );
        $this->assertSame('500 mg', $rows[0]['dose']);
        $this->assertSame('', $rows[0]['comments']);
    }

    /**
     * An empty instruction keeps the form, the interval, and the strength.
     */
    public function testMergeBuildsADoseWhenInstructionsAreEmpty(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Metoprolol',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'BID',
                    'size' => 10,
                    'unit_title' => 'mg',
                    'note' => 'with food',
                    'start_date' => '2026-02-02',
                ],
            ]
        );
        $this->assertSame('1 tablet BID 10 mg', $rows[0]['dose']);
        $this->assertSame('with food', $rows[0]['comments']);
        $this->assertSame('2026-02-02', $rows[0]['start']);
    }

    public function testAZeroStrengthIsLeftOffTheDose(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Metoprolol',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'BID',
                    'size' => 0,
                    'unit_title' => 'mg',
                ],
            ]
        );

        $this->assertSame('1 tablet BID', $rows[0]['dose']);
    }

    public function testMergeKeepsEachCombinationStrength(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Lisinopril-HCTZ',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'daily',
                    'size' => '20/12.5',
                    'unit_title' => 'mg',
                    'start_date' => '2026-02-01',
                ],
                [
                    'drug' => 'Lisinopril-HCTZ',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'daily',
                    'size' => '10/12.5',
                    'unit_title' => 'mg',
                    'start_date' => '2026-01-01',
                ],
            ]
        );
        $this->assertCount(2, $rows);
        $doses = array_column($rows, 'dose');
        sort($doses);
        $this->assertSame([
            '1 tablet daily 10/12.5 mg',
            '1 tablet daily 20/12.5 mg',
        ], $doses);
    }

    public function testMergeKeepsEachPercentStrength(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Hydrocortisone',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'cream',
                    'interval_title' => 'BID',
                    'size' => '1%',
                    'unit_title' => '',
                ],
                [
                    'drug' => 'Hydrocortisone',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'cream',
                    'interval_title' => 'BID',
                    'size' => '2%',
                    'unit_title' => '',
                ],
                [
                    'drug' => 'Hydrocortisone',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'cream',
                    'interval_title' => 'BID',
                    'size' => '0%',
                    'unit_title' => '',
                ],
            ]
        );

        $this->assertCount(3, $rows);
        $doses = array_column($rows, 'dose');
        sort($doses);
        $this->assertSame([
            '1 cream BID',
            '1 cream BID 1%',
            '1 cream BID 2%',
        ], $doses);
    }

    public function testMergeKeepsACommaPercentWithASpace(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [[
                'drug' => 'Cream',
                'dosage' => '1',
                'drug_dosage_instructions' => '',
                'form_title' => 'cream',
                'interval_title' => 'BID',
                'size' => '2,5 %',
                'unit_title' => '',
                'start_date' => '2026-01-01',
            ]]
        );
        $this->assertSame(['1 cream BID 2,5 %'], array_column($rows, 'dose'));
    }

    public function testMergeKeepsARatioStrength(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Epinephrine',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'solution',
                    'interval_title' => 'PRN',
                    'size' => '1:10000',
                    'unit_title' => 'mL',
                    'start_date' => '2026-02-01',
                ],
                [
                    'drug' => 'Epinephrine',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'solution',
                    'interval_title' => 'PRN',
                    'size' => '1:1000',
                    'unit_title' => 'mL',
                    'start_date' => '2026-01-01',
                ],
            ]
        );
        $doses = array_column($rows, 'dose');
        sort($doses);
        $this->assertSame([
            '1 solution PRN 1:1000 mL',
            '1 solution PRN 1:10000 mL',
        ], $doses);
    }

    public function testMergeKeepsACommaDecimalStrength(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Apixaban',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'BID',
                    'size' => '5,0',
                    'unit_title' => 'mg',
                    'start_date' => '2026-02-01',
                ],
                [
                    'drug' => 'Apixaban',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'BID',
                    'size' => '2,5',
                    'unit_title' => 'mg',
                    'start_date' => '2026-01-01',
                ],
                [
                    'drug' => 'Apixaban',
                    'dosage' => '1',
                    'drug_dosage_instructions' => '',
                    'form_title' => 'tablet',
                    'interval_title' => 'BID',
                    'size' => '0,0',
                    'unit_title' => 'mg',
                    'start_date' => '2026-01-15',
                ],
            ]
        );
        $this->assertCount(3, $rows);
        $doses = array_column($rows, 'dose');
        sort($doses);
        $this->assertSame([
            '1 tablet BID',
            '1 tablet BID 2,5 mg',
            '1 tablet BID 5,0 mg',
        ], $doses);
    }

    /**
     * Free-text instructions stay as written, and a missing note stays blank.
     */
    public function testMergeKeepsFreeTextInstructions(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Metoprolol',
                    'dosage' => '1',
                    'drug_dosage_instructions' => 'take with food',
                    'form_title' => 'tablet',
                    'size' => 10,
                    'unit_title' => 'mg',
                ],
            ]
        );
        $this->assertSame('1 take with food 10 mg', $rows[0]['dose']);
        $this->assertSame('', $rows[0]['comments']);
    }

    /**
     * A listed name and dose, and a blank title, stay off the inactive list.
     */
    public function testExcludeListedNamesDropsBlankTitles(): void
    {
        $rows = ActiveMedicationListService::excludeListedNames(
            [
                ['source' => 'issue', 'title' => '  ', 'dose' => '', 'start' => null, 'end' => null, 'comments' => ''],
                ['source' => 'issue', 'title' => 'Aspirin', 'dose' => '', 'start' => null, 'end' => null, 'comments' => ''],
            ],
            [
                ['title' => ''],
                ['title' => 'Aspirin'],
            ]
        );
        $this->assertSame([], $rows);
    }

    /**
     * The heading uses only the name columns that are non-empty strings.
     */
    public function testPatientNameSkipsBlankAndNonStringColumns(): void
    {
        $this->assertSame(
            'Ada Lovelace',
            ActiveMedicationListService::patientName([
                'title' => ' ',
                'fname' => 'Ada',
                'mname' => 3,
                'lname' => 'Lovelace',
            ])
        );
        $this->assertSame('', ActiveMedicationListService::patientName([]));
    }

    /**
     * A null date is blank. A formatter that does not return a string is blank.
     */
    public function testFormatListDateRejectsNullAndNonStringResults(): void
    {
        $this->assertSame('', ActiveMedicationListService::formatListDate(null, static fn (string $v): string => $v));
        $this->assertSame('', ActiveMedicationListService::formatListDate('2024-01-02', static fn (string $v): int => 1));
        $this->assertSame('01/02/2024', ActiveMedicationListService::formatListDate('2024-01-02', static fn (string $v): string => '01/02/2024'));
    }

    /**
     * An empty section says none. A filled section escapes the cell text.
     */
    public function testSectionHtmlCoversEmptyAndFilledLists(): void
    {
        $twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 4) . '/templates'),
            ['autoescape' => false]
        );
        $twig->addFilter(new TwigFilter(
            'text',
            static fn (?string $value): string => htmlspecialchars($value ?? '', ENT_NOQUOTES)
        ));
        $twig->addFilter(new TwigFilter(
            'attr',
            static fn (?string $value): string => htmlspecialchars($value ?? '', ENT_QUOTES)
        ));
        $translate = static fn (string $s): string => $s;
        $dates = static fn (?string $d): string => $d ?? '';
        $view = new ActiveMedicationSectionView($twig);
        $empty = $view->render('Active', [], $translate, $dates, 'table');
        $this->assertStringContainsString('>Active<', $empty);
        $this->assertStringContainsString('None{{Issues}}', $empty);
        $this->assertStringNotContainsString('<table', $empty);

        $filled = $view->render(
            'Inactive',
            [[
                'title' => 'A < B',
                'dose' => '10 mg',
                'start' => '2024-01-01',
                'end' => null,
                'comments' => 'note',
            ]],
            $translate,
            $dates,
            'table table-sm'
        );
        $this->assertStringContainsString('A &lt; B', $filled);
        $this->assertStringContainsString('>Medication<', $filled);
        $this->assertStringContainsString('class="table table-sm"', $filled);
        $this->assertStringContainsString('>note<', $filled);

        $quoted = $view->render(
            'Active',
            [[
                'title' => 'Aspirin',
                'dose' => '81 mg',
                'start' => '',
                'end' => null,
                'comments' => '',
            ]],
            $translate,
            $dates,
            'table" onclick="alert(1)'
        );
        $this->assertStringContainsString('class="table&quot; onclick=&quot;alert(1)"', $quoted);
        $this->assertStringNotContainsString('onclick="alert(1)"', $quoted);
    }

    public function testPrintHeadingOmitsForWhenTheNameIsBlank(): void
    {
        $twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 4) . '/templates'),
            ['autoescape' => false]
        );
        $twig->addFilter(new TwigFilter(
            'text',
            static fn (?string $value): string => htmlspecialchars($value ?? '', ENT_NOQUOTES)
        ));
        $twig->addFilter(new TwigFilter('xl', static fn (?string $value): string => (string) $value));
        $twig->addFilter(new TwigFilter('xlt', static fn (?string $value): string => (string) $value));
        $blank = $twig->render('patient/active_medications_print.html.twig', [
            'header' => '',
            'printScript' => ActiveMedicationPrintPage::printScript('', 0),
            'patientName' => '',
            'prescriptionsHidden' => false,
            'activeHtml' => '',
            'inactiveHtml' => '',
        ]);
        $this->assertStringContainsString('>Medications<', $blank);
        $this->assertStringContainsString('window.printlog_pid = 0;', $blank);
        $this->assertStringNotContainsString('Medications for', $blank);
        $named = $twig->render('patient/active_medications_print.html.twig', [
            'header' => '',
            'printScript' => ActiveMedicationPrintPage::printScript('', 42),
            'patientName' => 'Ada Lovelace',
            'prescriptionsHidden' => false,
            'activeHtml' => '',
            'inactiveHtml' => '',
        ]);
        $this->assertStringContainsString('Medications for Ada Lovelace', $named);
        $this->assertStringContainsString('window.printlog_pid = 42;', $named);
    }

    public function testMergeKeepsTheIssueWhenTheStartMatches(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Metformin',
                    'drug_dosage_instructions' => '500 mg daily',
                    'begdate' => '2024-01-01',
                ],
                [
                    'title' => 'Aspirin',
                    'drug_dosage_instructions' => '81 mg daily',
                ],
            ],
            [
                [
                    'drug' => 'Metformin',
                    'drug_dosage_instructions' => '500 mg daily',
                    'start_date' => '2024-01-01',
                ],
                [
                    'drug' => 'Aspirin',
                    'drug_dosage_instructions' => '81 mg daily',
                ],
            ]
        );
        $this->assertCount(2, $rows);
        $this->assertSame('issue', $rows[0]['source']);
        $this->assertSame('Aspirin', $rows[0]['title']);
        $this->assertSame('81 mg daily', $rows[0]['dose']);
        $this->assertSame('issue', $rows[1]['source']);
        $this->assertSame('Metformin', $rows[1]['title']);
        $this->assertSame('500 mg daily', $rows[1]['dose']);
    }

    /**
     * An undated issue keeps its comments when a dated prescription matches.
     */
    public function testMergeKeepsAnUndatedIssue(): void
    {
        $rows = ActiveMedicationListService::merge(
            [
                [
                    'title' => 'Aspirin',
                    'drug_dosage_instructions' => '81 mg daily',
                    'comments' => 'from the chart',
                ],
            ],
            [
                [
                    'drug' => 'Aspirin',
                    'drug_dosage_instructions' => '81 mg daily',
                    'start_date' => '2026-04-01',
                    'note' => 'from the prescription',
                ],
            ]
        );
        $this->assertCount(1, $rows);
        $this->assertSame('issue', $rows[0]['source']);
        $this->assertSame('from the chart', $rows[0]['comments']);
        $this->assertNull($rows[0]['start']);
    }

    public function testWhitespaceDifferencesInDoseAndNameAreDeduplicated(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Metformin',
                    'dosage' => '',
                    'drug_dosage_instructions' => '500 mg BID',
                    'start_date' => '2026-01-01',
                ],
                [
                    'drug' => '  metformin  ',
                    'dosage' => '',
                    'drug_dosage_instructions' => '500 mg  bid',
                    'start_date' => '2026-01-02',
                ],
            ],
        );

        $this->assertCount(1, $rows);
    }

    public function testWarfarinDifferentStrengthsWithSameInstructionsAreNotCollapsed(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => 'Warfarin',
                    'dosage' => '1',
                    'size' => '5',
                    'unit_title' => 'mg',
                    'drug_dosage_instructions' => 'Take 1 tablet daily',
                    'start_date' => '2026-01-01',
                ],
                [
                    'drug' => 'Warfarin',
                    'dosage' => '1',
                    'size' => '10',
                    'unit_title' => 'mg',
                    'drug_dosage_instructions' => 'Take 1 tablet daily',
                    'start_date' => '2026-01-02',
                ],
            ],
        );

        $this->assertCount(2, $rows);
        $doses = array_column($rows, 'dose');
        $this->assertContains('1 Take 1 tablet daily 5 mg', $doses);
        $this->assertContains('1 Take 1 tablet daily 10 mg', $doses);
    }

    public function testNameKeyHandlesInvalidUtf8WithoutThrowing(): void
    {
        $rows = ActiveMedicationListService::merge(
            [],
            [
                [
                    'drug' => "Drug\xFF  Alpha",
                    'dosage' => '',
                    'drug_dosage_instructions' => '500 mg BID',
                    'start_date' => '2026-01-01',
                ],
                [
                    'drug' => "drug\xFF alpha",
                    'dosage' => '',
                    'drug_dosage_instructions' => '500 mg  bid',
                    'start_date' => '2026-01-02',
                ],
            ],
        );

        $this->assertCount(1, $rows);
    }

    public function testPartitionByActiveSplitsSingleQueryRows(): void
    {
        $rows = [
            ['title' => 'Aspirin', 'is_active' => 1],
            ['title' => 'Ibuprofen', 'is_active' => '1'],
            ['title' => 'OldMed', 'is_active' => 0],
            ['title' => 'LegacyMed'],
        ];
        $parts = ActiveMedicationListService::partitionByActive($rows);
        $this->assertCount(2, $parts['active']);
        $this->assertCount(2, $parts['inactive']);
        $this->assertSame('Aspirin', $parts['active'][0]['title']);
        $this->assertSame('Ibuprofen', $parts['active'][1]['title']);
        $this->assertSame('OldMed', $parts['inactive'][0]['title']);
        $this->assertSame('LegacyMed', $parts['inactive'][1]['title']);
    }

    public function testReconcilesLinkedPrescriptionAndGeneratedMedicationIssue(): void
    {
        $issues = [[
            'title' => 'Lisinopril',
            'drug_dosage_instructions' => "10mg\t\t1 in tablet BID",
            'begdate' => '2026-01-10',
            'enddate' => null,
            'comments' => '',
            'prescription_id' => 42,
        ]];
        $prescriptions = [[
            'prescription_id' => 42,
            'drug' => 'Lisinopril',
            'dosage' => '1',
            'form_title' => 'tablet',
            'interval_title' => 'BID',
            'size' => '10',
            'unit_title' => 'mg',
            'start_date' => '2026-01-10',
            'end_date' => null,
            'note' => '',
        ]];

        $merged = ActiveMedicationListService::merge($issues, $prescriptions);
        $this->assertCount(1, $merged);
        $this->assertSame('Lisinopril', $merged[0]['title']);
    }

    public function testKeepsBothStrengthsWhenTheIssueLinkIsStale(): void
    {
        // The 5 mg prescription rewrote the issue created for the 2 mg one,
        // and the issue kept its link to the 2 mg prescription.
        $issues = [[
            'title' => 'Warfarin',
            'drug_dosage_instructions' => "5mg\t\t1 in tablet daily",
            'begdate' => '2026-01-10',
            'enddate' => null,
            'comments' => '',
            'prescription_id' => 7,
        ]];
        $prescriptions = [
            [
                'prescription_id' => 7,
                'drug' => 'Warfarin',
                'dosage' => '1',
                'form_title' => 'tablet',
                'interval_title' => 'daily',
                'size' => '2',
                'unit_title' => 'mg',
                'start_date' => '2026-01-10',
                'end_date' => null,
                'note' => '',
            ],
            [
                'prescription_id' => 8,
                'drug' => 'Warfarin',
                'dosage' => '1',
                'form_title' => 'tablet',
                'interval_title' => 'daily',
                'size' => '5',
                'unit_title' => 'mg',
                'start_date' => '2026-01-10',
                'end_date' => null,
                'note' => '',
            ],
        ];

        $merged = ActiveMedicationListService::merge($issues, $prescriptions);
        $doses = array_map(static fn (array $row): string => $row['dose'], $merged);
        $this->assertContains('1 tablet daily 2 mg', $doses);
        $this->assertNotContains('1 tablet daily 2 mg', array_slice($doses, 1), 'the 2 mg row appears once');
    }

    public function testExcludesInactiveIssueLinkedToActivePrescriptionWithMatchingDose(): void
    {
        $activePrescriptions = [[
            'prescription_id' => 42,
            'drug' => 'Lisinopril',
            'dosage' => '1',
            'form_title' => 'tablet',
            'interval_title' => 'BID',
            'size' => '10',
            'unit_title' => 'mg',
        ]];
        $inactiveIssues = [
            [
                'title' => 'Lisinopril',
                'drug_dosage_instructions' => "10mg\t\t1 in tablet BID",
                'prescription_id' => 42,
            ],
            [
                'title' => 'Lisinopril',
                'drug_dosage_instructions' => "20mg\t\t1 in tablet daily",
                'prescription_id' => 42,
            ],
        ];

        $remaining = ActiveMedicationListService::excludeLinkedIssues($inactiveIssues, $activePrescriptions);
        $this->assertCount(1, $remaining);
        $this->assertSame("20mg\t\t1 in tablet daily", $remaining[0]['drug_dosage_instructions']);
    }

    public function testExcludesInactivePrescriptionLinkedToActiveIssueWithMatchingDose(): void
    {
        $activeIssues = [[
            'title' => 'Lisinopril',
            'drug_dosage_instructions' => "10mg\t\t1 in tablet BID",
            'prescription_id' => 42,
        ]];
        $inactivePrescriptions = [
            [
                'prescription_id' => 42,
                'drug' => 'Lisinopril',
                'dosage' => '1',
                'form_title' => 'tablet',
                'interval_title' => 'BID',
                'size' => '10',
                'unit_title' => 'mg',
            ],
            [
                'prescription_id' => 43,
                'drug' => 'Lisinopril',
                'dosage' => '1',
                'form_title' => 'tablet',
                'interval_title' => 'daily',
                'size' => '20',
                'unit_title' => 'mg',
            ],
        ];

        $remaining = ActiveMedicationListService::excludeLinkedPrescriptions($inactivePrescriptions, $activeIssues);
        $this->assertCount(1, $remaining);
        $this->assertSame(43, $remaining[0]['prescription_id']);
    }

    public function testKeepsUnlinkedDifferentDosesSeparate(): void
    {
        $issues = [[
            'title' => 'Lisinopril',
            'drug_dosage_instructions' => '10 mg daily',
            'begdate' => '2026-01-10',
            'enddate' => null,
            'comments' => '',
            'prescription_id' => null,
        ]];
        $prescriptions = [[
            'prescription_id' => 99,
            'drug' => 'Lisinopril',
            'dosage' => '1',
            'form_title' => 'tablet',
            'interval_title' => 'daily',
            'size' => '20',
            'unit_title' => 'mg',
            'start_date' => '2026-02-01',
            'end_date' => null,
            'note' => '',
        ]];

        $merged = ActiveMedicationListService::merge($issues, $prescriptions);
        $this->assertCount(2, $merged);
    }
}
