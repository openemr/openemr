<?php

/**
 * Verify patient report headings and search options use standard form nicknames.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\PatientReportFormTitles;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class PatientReportFormTitlesTest extends TestCase
{
    private bool $translationWasDisabled;

    protected function setUp(): void
    {
        $this->translationWasDisabled = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWasDisabled);
    }

    public function testOnlyTheGenericNewPatientLabelBecomesEncounter(): void
    {
        $titles = new PatientReportFormTitles([]);
        self::assertSame('Encounter', $titles->title('newpatient', 'New Patient Encounter'));
        self::assertSame('Home visit', $titles->title('newpatient', 'Home visit'));
        self::assertSame('New Patient Encounter', $titles->title('LBFnote', 'New Patient Encounter'));
    }

    public function testConfiguredNicknamesTakePrecedenceOverStoredNames(): void
    {
        $titles = new PatientReportFormTitles([
            ['directory' => 'newpatient', 'nickname' => ' Visit '],
            ['directory' => 'soap', 'name' => 'SOAP', 'nickname' => 'Notes & Plans'],
        ]);
        self::assertSame('Visit', $titles->title('newpatient', 'New Patient Encounter'));
        self::assertSame('Notes & Plans', $titles->title('soap', 'SOAP'));
        self::assertSame('', $titles->title('soap', null));
    }

    public function testNicknamesDoNotReplaceCustomTitlesOrOrderDetails(): void
    {
        $titles = new PatientReportFormTitles([
            ['directory' => 'newpatient', 'name' => 'New Encounter Form', 'nickname' => 'Visit'],
            ['directory' => 'procedure_order', 'name' => 'Procedure Order', 'nickname' => 'Orders'],
            ['directory' => 'clinical_notes', 'name' => 'Clinical Notes', 'nickname' => 'Notes'],
            ['directory' => 'eye_mag', 'name' => 'Eye Exam', 'nickname' => 'Vision'],
        ]);
        self::assertSame('Home visit', $titles->title('newpatient', 'Home visit'));
        self::assertSame('Lab-A-12-2026-01-02', $titles->title('procedure_order', 'Lab-A-12-2026-01-02'));
        self::assertSame('Lab-B-13-2026-01-03', $titles->title('procedure_order', 'Lab-B-13-2026-01-03'));
        self::assertSame('Notes', $titles->title('clinical_notes', 'Clinical Notes Form'));
        self::assertSame('Vision', $titles->title('eye_mag', 'eye_mag'));
    }

    public function testMiscBillingNicknameOnlyReplacesTheStandardStoredLabel(): void
    {
        $titles = new PatientReportFormTitles([
            ['directory' => 'misc_billing_options', 'name' => 'Misc Billing Options HCFA', 'nickname' => 'Billing'],
            ['directory' => 'other', 'name' => 'Misc Billing Options HCFA', 'nickname' => 'Other'],
        ]);
        self::assertSame('Billing', $titles->title('misc_billing_options', 'Misc Billing Options'));
        self::assertSame('Custom billing note', $titles->title('misc_billing_options', 'Custom billing note'));
        self::assertSame('Misc Billing Options', $titles->title('other', 'Misc Billing Options'));
    }

    public function testEmptyAndAmbiguousNicknamesKeepTheOriginalFormTitle(): void
    {
        $titles = new PatientReportFormTitles([
            ['directory' => 'vitals', 'nickname' => '  '],
            ['directory' => 'soap', 'name' => 'SOAP', 'nickname' => '0'],
            ['directory' => 'shared', 'name' => 'Custom note', 'nickname' => 'First'],
            ['directory' => 'shared', 'name' => 'Custom note', 'nickname' => 'Second'],
            ['directory' => 'questionnaire_assessments', 'nickname' => 'New Questionnaire'],
        ]);
        self::assertSame('Vitals', $titles->title('vitals', 'Vitals'));
        self::assertSame('SOAP', $titles->title('soap', 'SOAP'));
        self::assertSame('Custom note', $titles->title('shared', 'Custom note'));
        self::assertSame('Sleep study', $titles->title('questionnaire_assessments', 'Sleep study'));
    }
}
