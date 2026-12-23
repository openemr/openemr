<?php

/**
 * Database tests for loading the clinical document template placeholders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\DocumentTemplates;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\DocumentTemplates\ClinicalPlaceholder;
use OpenEMR\Services\DocumentTemplates\ClinicalPlaceholderLoader;
use OpenEMR\Services\DocumentTemplates\ClinicalPlaceholders;
use OpenEMR\Services\DocumentTemplates\DocumentTemplateRender;
use OpenEMR\Services\VitalsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClinicalPlaceholderLoaderTest extends TestCase
{
    private const PID = 990771;
    private const ENCOUNTER = 990771;
    private const USERNAME_PREFIX = 'clinical-placeholder-test-';

    /** @var list<array{string, int}> table and id of each row this test inserted, in insertion order */
    private array $created = [];
    private ?string $savedAgeDisplayFormat = null;
    private ?string $savedAgeDisplayLimit = null;

    protected function setUp(): void
    {
        // Show whole-year ages, whatever the site's age display preference.
        $globals = OEGlobalsBag::getInstance();
        $this->savedAgeDisplayFormat = $globals->has('age_display_format') ? $globals->getString('age_display_format') : null;
        $this->savedAgeDisplayLimit = $globals->has('age_display_limit') ? $globals->getString('age_display_limit') : null;
        $globals->set('age_display_format', '0');

        // The loader reads each of these tables by PID, so a row in any of them would leak into the results.
        foreach (['patient_data', 'form_encounter', 'forms', 'form_vitals'] as $table) {
            $existing = QueryUtils::fetchRecords(
                'SELECT pid FROM ' . QueryUtils::escapeTableName($table) . ' WHERE pid = ? LIMIT 1',
                [self::PID],
            );
            if ($existing !== []) {
                $this->markTestSkipped('PID ' . self::PID . ' already has rows in ' . $table . ' in this database.');
            }
        }
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->savedAgeDisplayFormat === null) {
            $globals->remove('age_display_format');
        } else {
            $globals->set('age_display_format', $this->savedAgeDisplayFormat);
        }
        if ($this->savedAgeDisplayLimit === null) {
            $globals->remove('age_display_limit');
        } else {
            $globals->set('age_display_limit', $this->savedAgeDisplayLimit);
        }
        foreach (array_reverse($this->created) as [$table, $id]) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?', [$id]);
        }
    }

    public function testUsesPrimaryProviderAndLatestNonzeroVitals(): void
    {
        $primary = $this->user('Dr.', 'Pat', 'Q', 'Primary', 'Family Medicine');
        $this->patient($primary);
        $this->vitals('2026-01-05 09:00:00', weight: '150', height: '70', bmi: '21.5');
        // A later visit that recorded no height keeps the earlier height.
        $this->vitals('2026-02-05 09:00:00', weight: '155', height: '0', bmi: '22.2');
        // A deleted form is ignored even though it is the latest.
        $this->vitals('2026-03-05 09:00:00', weight: '300', height: '80', bmi: '33', deleted: true);

        $values = $this->load(0, VitalsService::MEASUREMENT_PERSIST_IN_USA);

        $this->assertSame('155 lb', $values->value(ClinicalPlaceholder::PatientWeight));
        $this->assertSame('70 in', $values->value(ClinicalPlaceholder::PatientHeight));
        $this->assertSame('22.2', $values->value(ClinicalPlaceholder::PatientBMI));
        $this->assertSame('Dr. Pat Q Primary', $values->value(ClinicalPlaceholder::ProviderName));
        $this->assertSame('Family Medicine', $values->value(ClinicalPlaceholder::ProviderSpecialty));
        // PatientService::getPatientAge() returns whole years as an int.
        $this->assertMatchesRegularExpression('/^\d+$/', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testPrefersEncounterProvider(): void
    {
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $treating = $this->user('', 'Tess', '', 'Treating', 'Cardiology');
        $this->patient($primary);
        $this->insert(
            'form_encounter',
            'INSERT INTO form_encounter (pid, encounter, provider_id, date) VALUES (?, ?, ?, ?)',
            [self::PID, self::ENCOUNTER, $treating, '2026-02-05 09:00:00'],
        );

        $this->vitals('2026-02-05 09:30:00', weight: '154.3', height: '70', bmi: '22.1');
        // Vitals taken after the encounter's day are not part of it.
        $this->vitals('2026-02-06 09:00:00', weight: '300', height: '80', bmi: '33');

        $values = $this->load(self::ENCOUNTER, VitalsService::MEASUREMENT_METRIC_ONLY);

        $this->assertSame('Tess Treating', $values->value(ClinicalPlaceholder::ProviderName));
        $this->assertSame('Cardiology', $values->value(ClinicalPlaceholder::ProviderSpecialty));
        $this->assertSame('70 kg', $values->value(ClinicalPlaceholder::PatientWeight));
        $this->assertSame('177.8 cm', $values->value(ClinicalPlaceholder::PatientHeight));
        $this->assertSame('22.1', $values->value(ClinicalPlaceholder::PatientBMI));
        // DOB 1980-06-15 at the 2026-02-05 encounter, not today.
        $this->assertSame('45', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testYearsMonthsDaysAgeCountsFromEndOfShortMonth(): void
    {
        OEGlobalsBag::getInstance()->set('age_display_format', '1');
        OEGlobalsBag::getInstance()->set('age_display_limit', '5');
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary, '2026-01-31');
        $this->insert(
            'form_encounter',
            'INSERT INTO form_encounter (pid, encounter, provider_id, date) VALUES (?, ?, ?, ?)',
            [self::PID, self::ENCOUNTER, $primary, '2026-03-01 09:00:00'],
        );

        $values = $this->load(self::ENCOUNTER, VitalsService::MEASUREMENT_PERSIST_IN_USA);

        // February 2026 has 28 days, so January 31 to March 1 is one month and one day.
        $this->assertSame('0y 1m 1d', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testYearsMonthsDaysAgeSkipsCenturyLeapDay(): void
    {
        OEGlobalsBag::getInstance()->set('age_display_format', '1');
        OEGlobalsBag::getInstance()->set('age_display_limit', '5');
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary, '2100-01-28');
        $this->insert(
            'form_encounter',
            'INSERT INTO form_encounter (pid, encounter, provider_id, date) VALUES (?, ?, ?, ?)',
            [self::PID, self::ENCOUNTER, $primary, '2100-03-01 09:00:00'],
        );

        $values = $this->load(self::ENCOUNTER, VitalsService::MEASUREMENT_PERSIST_IN_USA);

        // 2100 is not a leap year, so February 2100 has 28 days.
        $this->assertSame('0y 1m 1d', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testRendererSubstitutesPlaceholders(): void
    {
        $primary = $this->user('Dr.', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary);
        $this->vitals('2026-01-05 09:00:00', weight: '150', height: '70', bmi: '21.5');

        $html = $this->renderer($primary)->doRender(
            null,
            '<p>{PatientName}|{ProviderName}|{ProviderSpecialty}|{PatientBMI}|{GRP}{PatientBMI}{/GRP}</p>',
        );

        $this->assertStringContainsString('Test Placeholder|Dr. Pat Primary|Family Medicine|21.5|BMI: 21.5', $html);
    }

    /**
     * @return iterable<string, array{string}>
     * @codeCoverageIgnore
     */
    public static function noEmbeddedFormProvider(): iterable
    {
        yield 'plain' => [''];
        yield 'unparsed questionnaire-like text' => ["{QuestionnaireFoo}\n"];
        yield 'unparsed encounter-form-like text' => ["{EncounterForm:bad name}\n"];
        yield 'incomplete questionnaire' => ["{Questionnaire:\n"];
        yield 'incomplete LOINC questionnaire' => ["{QuestionnaireURLLoinc|example}\n"];
    }

    #[DataProvider('noEmbeddedFormProvider')]
    public function testRendererReadsEncounterFieldAsVisitWithoutEmbeddedForm(string $prefix): void
    {
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $visit = $this->user('', 'Vic', '', 'Visit', 'Cardiology');
        $this->patient($primary);
        $this->encounterWithProvider($visit);

        $html = $this->renderer($primary, self::ENCOUNTER)->doRender(null, $prefix . '<p>{ProviderName}</p>');

        $this->assertStringContainsString('<p>Vic Visit</p>', $html);
    }

    /**
     * @return iterable<string, array{string}>
     * @codeCoverageIgnore
     */
    public static function embeddedFormProvider(): iterable
    {
        yield 'encounter form' => ['{EncounterForm:LBFtest}'];
        yield 'questionnaire' => ['{Questionnaire:test}'];
        yield 'encoded braces' => ['&#123;EncounterForm:LBFtest&#125;'];
    }

    #[DataProvider('embeddedFormProvider')]
    public function testRendererIgnoresEncounterFieldWithEmbeddedForm(string $directive): void
    {
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $visit = $this->user('', 'Vic', '', 'Visit', 'Cardiology');
        $this->patient($primary);
        // The stored form ID happens to match one of the patient's visits.
        $this->encounterWithProvider($visit);

        $html = $this->renderer($primary, self::ENCOUNTER)->doRender(null, $directive . "\n<p>{ProviderName}</p>");

        $this->assertStringContainsString('<p>Pat Primary</p>', $html);
    }

    public function testRendererReloadsClinicalValuesForEachRender(): void
    {
        $primary = $this->user('', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary);
        $this->vitals('2026-01-05 09:00:00', weight: '150', height: '70', bmi: '21.5');
        $renderer = $this->renderer($primary);

        $first = $renderer->doRender(null, '<p>{PatientBMI}</p>');
        $this->vitals('2026-01-06 09:00:00', weight: '160', height: '70', bmi: '23');
        $second = $renderer->doRender(null, '<p>{PatientBMI}</p>');

        $this->assertStringContainsString('<p>21.5</p>', $first);
        $this->assertStringContainsString('<p>23</p>', $second);
    }

    public function testRendererEncodesQuotesInClinicalValues(): void
    {
        $primary = $this->user('', 'Pat', '', 'O\'Neil', 'Say "Ah"');
        $this->patient($primary);

        $html = $this->renderer($primary)->doRender(
            null,
            '<p title="{ProviderSpecialty}">{ProviderName}</p>',
        );

        $this->assertStringContainsString('<p title="Say &quot;Ah&quot;">Pat O\'Neil</p>', $html);
    }

    public function testOmitsVitalsWhenViewerMayNotSeeThem(): void
    {
        $primary = $this->user('Dr.', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary);
        $this->vitals('2026-01-05 09:00:00', weight: '150', height: '70', bmi: '21.5');

        $values = (new ClinicalPlaceholderLoader(vitalsAllowed: false))->load(self::PID, 0);

        $this->assertSame('', $values->value(ClinicalPlaceholder::PatientWeight));
        $this->assertSame('', $values->value(ClinicalPlaceholder::PatientHeight));
        $this->assertSame('', $values->value(ClinicalPlaceholder::PatientBMI));
        $this->assertSame('Dr. Pat Primary', $values->value(ClinicalPlaceholder::ProviderName));
        $this->assertNotSame('', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testUnknownPatientYieldsEmptyValues(): void
    {
        $values = $this->load(0, VitalsService::MEASUREMENT_PERSIST_IN_USA);

        foreach (ClinicalPlaceholder::cases() as $placeholder) {
            $this->assertSame('', $values->value($placeholder), $placeholder->name);
        }
    }

    private function load(int $encounter, int $units): ClinicalPlaceholders
    {
        return (new ClinicalPlaceholderLoader(unitsOfMeasurement: $units, vitalsAllowed: true))
            ->load(self::PID, $encounter);
    }

    private function renderer(int $user, ?int $encounter = null): DocumentTemplateRender
    {
        return new DocumentTemplateRender(self::PID, $user, $encounter, clinicalLoader: new ClinicalPlaceholderLoader(vitalsAllowed: true));
    }

    private function encounterWithProvider(int $providerId): void
    {
        $this->insert(
            'form_encounter',
            'INSERT INTO form_encounter (pid, encounter, provider_id, date) VALUES (?, ?, ?, ?)',
            [self::PID, self::ENCOUNTER, $providerId, '2026-02-05 09:00:00'],
        );
    }

    private function user(string $title, string $fname, string $mname, string $lname, string $specialty): int
    {
        return $this->insert(
            'users',
            'INSERT INTO users (username, title, fname, mname, lname, specialty) VALUES (?, ?, ?, ?, ?, ?)',
            [self::USERNAME_PREFIX . $lname, $title, $fname, $mname, $lname, $specialty],
        );
    }

    private function patient(int $providerId, string $dob = '1980-06-15'): void
    {
        $this->insert(
            'patient_data',
            'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, providerID) VALUES (?, ?, ?, ?, ?, ?)',
            [self::PID, 'CPT-' . self::PID, 'Test', 'Placeholder', $dob, $providerId],
        );
    }

    private function vitals(string $date, string $weight, string $height, string $bmi, bool $deleted = false): void
    {
        $vitalsId = $this->insert(
            'form_vitals',
            'INSERT INTO form_vitals (pid, date, weight, height, BMI) VALUES (?, ?, ?, ?, ?)',
            [self::PID, $date, $weight, $height, $bmi],
        );
        $this->insert(
            'forms',
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir, deleted) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$date, self::ENCOUNTER, 'Vitals', $vitalsId, self::PID, 'vitals', $deleted ? 1 : 0],
        );
    }

    /**
     * @param list<mixed> $binds
     */
    private function insert(string $table, string $sql, array $binds): int
    {
        $id = QueryUtils::sqlInsert($sql, $binds);
        $this->created[] = [$table, $id];
        return $id;
    }
}
