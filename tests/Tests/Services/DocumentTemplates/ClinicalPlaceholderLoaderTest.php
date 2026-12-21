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
use PHPUnit\Framework\TestCase;

final class ClinicalPlaceholderLoaderTest extends TestCase
{
    private const PID = 990771;
    private const ENCOUNTER = 990771;
    private const USERNAME_PREFIX = 'clinical-placeholder-test-';

    /** @var list<int> */
    private array $userIds = [];
    private bool $ownsPid = false;
    private ?string $savedAgeDisplayFormat = null;

    protected function setUp(): void
    {
        // Show whole-year ages, whatever the site's age display preference.
        $globals = OEGlobalsBag::getInstance();
        $this->savedAgeDisplayFormat = $globals->has('age_display_format') ? $globals->getString('age_display_format') : null;
        $globals->set('age_display_format', '0');

        $existing = QueryUtils::fetchRecords('SELECT pid FROM patient_data WHERE pid = ? LIMIT 1', [self::PID]);
        if ($existing !== []) {
            $this->markTestSkipped('PID ' . self::PID . ' belongs to an existing patient in this database.');
        }
        $this->ownsPid = true;
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->savedAgeDisplayFormat === null) {
            $globals->remove('age_display_format');
        } else {
            $globals->set('age_display_format', $this->savedAgeDisplayFormat);
        }
        if ($this->ownsPid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_vitals WHERE pid = ?', [self::PID]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        }
        foreach ($this->userIds as $userId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$userId]);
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
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_encounter (pid, encounter, provider_id, date) VALUES (?, ?, ?, ?)',
            [self::PID, self::ENCOUNTER, $treating, '2026-02-05 09:00:00'],
        );

        $values = $this->load(self::ENCOUNTER, VitalsService::MEASUREMENT_METRIC_ONLY);

        $this->assertSame('Tess Treating', $values->value(ClinicalPlaceholder::ProviderName));
        $this->assertSame('Cardiology', $values->value(ClinicalPlaceholder::ProviderSpecialty));
        $this->assertSame('', $values->value(ClinicalPlaceholder::PatientWeight));
        // DOB 1980-06-15 at the 2026-02-05 encounter, not today.
        $this->assertSame('45', $values->value(ClinicalPlaceholder::PatientAge));
    }

    public function testRendererSubstitutesPlaceholders(): void
    {
        $primary = $this->user('Dr.', 'Pat', '', 'Primary', 'Family Medicine');
        $this->patient($primary);
        $this->vitals('2026-01-05 09:00:00', weight: '150', height: '70', bmi: '21.5');

        $html = (new DocumentTemplateRender(self::PID, $primary))->doRender(
            null,
            '<p>{PatientName}|{ProviderName}|{ProviderSpecialty}|{PatientBMI}|{GRP}{PatientBMI}{/GRP}</p>',
        );

        $this->assertStringContainsString('Test Placeholder|Dr. Pat Primary|Family Medicine|21.5|BMI: 21.5', $html);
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
        return (new ClinicalPlaceholderLoader(unitsOfMeasurement: $units))->load(self::PID, $encounter);
    }

    private function user(string $title, string $fname, string $mname, string $lname, string $specialty): int
    {
        $userId = QueryUtils::sqlInsert(
            'INSERT INTO users (username, title, fname, mname, lname, specialty) VALUES (?, ?, ?, ?, ?, ?)',
            [self::USERNAME_PREFIX . $lname, $title, $fname, $mname, $lname, $specialty],
        );
        $this->userIds[] = $userId;
        return $userId;
    }

    private function patient(int $providerId): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, providerID) VALUES (?, ?, ?, ?, ?, ?)',
            [self::PID, 'CPT-' . self::PID, 'Test', 'Placeholder', '1980-06-15', $providerId],
        );
    }

    private function vitals(string $date, string $weight, string $height, string $bmi, bool $deleted = false): void
    {
        $vitalsId = QueryUtils::sqlInsert(
            'INSERT INTO form_vitals (pid, date, weight, height, BMI) VALUES (?, ?, ?, ?, ?)',
            [self::PID, $date, $weight, $height, $bmi],
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir, deleted) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$date, self::ENCOUNTER, 'Vitals', $vitalsId, self::PID, 'vitals', $deleted ? 1 : 0],
        );
    }
}
