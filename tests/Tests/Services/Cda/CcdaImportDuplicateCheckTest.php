<?php

/**
 * The C-CDA import script skips a file whose duplicate check fails, instead of importing it anyway.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cda;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Cda\CdaComponentParseHelpers;
use OpenEMR\Tests\Support\WebUserCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class CcdaImportDuplicateCheckTest extends TestCase
{
    /** Well above what the test database hands out. */
    private const PID = 990000301;

    private const NAME = '<name><given>Dupe</given><family>Fixture</family></name>';
    private const BIRTH_DATE = '<birthTime value="19800203"/>';
    private const ADDRESS = '<addr><streetAddressLine>1 Test Way</streetAddressLine><city>Portland</city>'
        . '<state>OR</state><postalCode>97201</postalCode></addr>';

    private string $sourcePath = '';

    protected function setUp(): void
    {
        $this->sourcePath = sys_get_temp_dir() . '/ccda-import-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->sourcePath);
        // A document waiting for review, which a skipped file must not clear.
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO audit_master (
                pid, user_id, approval_status, modified_time, ip_address, type
            )
            VALUES (?, 1, 1, NOW(), '127.0.0.1', 1)
            SQL,
            [self::PID]
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->sourcePath);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM audit_master WHERE pid = ?', [self::PID]);
    }

    #[DataProvider('uncheckableFileProvider')]
    public function testSkipsAFileItCannotCheck(string $contents, string $reason): void
    {
        $this->assertSkipped($contents, $reason);
    }

    public function testSkipsADuplicateItCannotMove(): void
    {
        $this->addPatient('1 Test Way', 'Portland', 'OR', '97201');
        // A directory where the file would go.
        (new Filesystem())->mkdir($this->sourcePath . '/duplicates/patient.xml');

        $this->assertSkipped(
            self::document(self::ADDRESS, self::NAME . self::BIRTH_DATE),
            'Failed to move file to: ' . $this->sourcePath . '/duplicates/patient.xml',
            ['--enableMoves=true']
        );
    }

    public function testFindsADuplicateWithoutAnAddress(): void
    {
        $this->addPatient('', '', '', '');

        $this->assertCount(1, $this->duplicatesOf(self::document('', self::NAME . self::BIRTH_DATE)));
    }

    public function testFindsADuplicateWhoseBirthDateHasATimeZone(): void
    {
        $this->addPatient('1 Test Way', 'Portland', 'OR', '97201');

        $this->assertCount(1, $this->duplicatesOf(
            self::document(self::ADDRESS, self::NAME . '<birthTime value="198002031200-0500"/>')
        ));
    }

    public function testRestoresTheAuditLogWhenTheImportStops(): void
    {
        (new Filesystem())->dumpFile($this->sourcePath . '/patient.xml', '');
        // Loaded before the script, so it stands in for the real class.
        $broken = $this->sourcePath . '/broken/helpers.php';
        (new Filesystem())->dumpFile($broken, <<<'PHP'
            <?php
            namespace OpenEMR\Services\Cda;
            class CdaComponentParseHelpers
            {
                public static function parseCcdaPatientRole(): array
                {
                    throw new \Error('A coding error');
                }
            }
            PHP);
        $saved = $this->auditLogSettings();
        QueryUtils::sqlStatementThrowException("UPDATE globals SET gl_value = '1' WHERE gl_name = 'enable_auditlog'");
        QueryUtils::sqlStatementThrowException("UPDATE globals SET gl_value = '1' WHERE gl_name = 'gbl_force_log_breakglass'");

        try {
            $import = $this->import(['--isDev=true'], ['-d', 'auto_prepend_file=' . $broken]);
            $restored = $this->auditLogSettings();
        } finally {
            foreach ($saved as $setting) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE globals SET gl_value = ? WHERE gl_name = ?',
                    [$setting['gl_value'], $setting['gl_name']]
                );
            }
        }

        $this->assertStringContainsString('Development Mode is ON', $import->getOutput(), $import->getErrorOutput());
        $this->assertStringNotContainsString('Finished patients import', $import->getOutput());
        $this->assertNotSame(0, $import->getExitCode());
        $this->assertSame(['1', '1'], array_column($restored, 'gl_value'));
    }

    /**
     * @return list<array<mixed>>
     */
    private function auditLogSettings(): array
    {
        return QueryUtils::fetchRecords(
            "SELECT gl_name, gl_value FROM globals WHERE gl_name IN ('enable_auditlog', 'gbl_force_log_breakglass')"
        );
    }

    /**
     * @param list<string> $options
     */
    private function assertSkipped(string $contents, string $reason, array $options = []): void
    {
        $file = $this->sourcePath . '/patient.xml';
        (new Filesystem())->dumpFile($file, $contents);

        $import = $this->import(['--isDev=false', ...$options]);
        $output = $import->getOutput();
        $this->assertStringContainsString('Duplicate check failed. Skipping: ' . $file, $output, $import->getErrorOutput());
        $this->assertStringContainsString($reason, $output);
        $this->assertStringNotContainsString('CCDA import failed', $output, 'the import did not start');
        $this->assertStringContainsString('Finished patients import: 0 imported, 1 failed', $output);
        $this->assertSame(1, $import->getExitCode(), $import->getErrorOutput());
        $this->assertFileExists($file);
        $this->assertCount(
            1,
            QueryUtils::fetchRecords('SELECT id FROM audit_master WHERE pid = ?', [self::PID]),
            'the document waiting for review is still there'
        );
    }

    /**
     * @param list<string> $options
     * @param list<string> $phpOptions
     */
    private function import(array $options, array $phpOptions = []): Process
    {
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();
        $import = new Process(WebUserCommand::wrap([
            PHP_BINARY,
            ...$phpOptions,
            $projectDir . '/contrib/util/ccda_import/import_ccda.php',
            '--sourcePath=' . $this->sourcePath,
            '--site=default',
            '--openemrPath=' . $projectDir,
            '--dedup=true',
            ...$options,
        ]), $projectDir, ['OPENEMR_ENABLE_CCDA_IMPORT' => '1'], timeout: 120);
        $import->run();
        return $import;
    }

    /**
     * @return array<mixed>
     */
    private function duplicatesOf(string $contents): array
    {
        $file = $this->sourcePath . '/patient.xml';
        (new Filesystem())->dumpFile($file, $contents);
        return CdaComponentParseHelpers::checkDuplicatePatient(CdaComponentParseHelpers::parseCcdaPatientRole($file));
    }

    private function addPatient(string $street, string $city, string $state, string $postalCode): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO patient_data (
                pid, fname, lname, dob, phone_home, street, city, state, postal_code
            )
            VALUES (?, 'Dupe', 'Fixture', '1980-02-03', '5035550142', ?, ?, ?, ?)
            SQL,
            [self::PID, $street, $city, $state, $postalCode]
        );
    }

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    private static function document(string $address, string $patient): string
    {
        return '<ClinicalDocument xmlns="urn:hl7-org:v3"><recordTarget><patientRole>' . $address
            . '<telecom value="tel:5035550142"/><patient>' . $patient . '</patient>'
            . '</patientRole></recordTarget></ClinicalDocument>';
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function uncheckableFileProvider(): array
    {
        return [
            'empty' => ['', 'The file is empty or cannot be read.'],
            'not XML' => ['not XML', 'The file is not valid XML.'],
            'no default namespace' => ['<ClinicalDocument/>', 'The document has no default XML namespace.'],
            'no patient section' => ['<ClinicalDocument xmlns="urn:hl7-org:v3"/>', 'No <patientRole> section found.'],
            'no patient in the section' => [
                '<ClinicalDocument xmlns="urn:hl7-org:v3"><recordTarget><patientRole/></recordTarget></ClinicalDocument>',
                'No <patient> element found.',
            ],
            'no name' => [self::document(self::ADDRESS, self::BIRTH_DATE), 'The patient has no first or last name.'],
            'no birth date' => [self::document(self::ADDRESS, self::NAME), 'The patient has no complete birth date.'],
            'year of birth only' => [
                self::document(self::ADDRESS, self::NAME . '<birthTime value="1980"/>'),
                'The patient has no complete birth date.',
            ],
            'birth date without a day' => [
                self::document(self::ADDRESS, self::NAME . '<birthTime value="19800200"/>'),
                'The patient has no complete birth date.',
            ],
            'birth date not on the calendar' => [
                self::document(self::ADDRESS, self::NAME . '<birthTime value="20230229"/>'),
                'The patient has no complete birth date.',
            ],
        ];
    }
}
