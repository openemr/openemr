<?php

/**
 * The C-CDA import script skips a file whose duplicate check fails, instead of importing it anyway.
 *
 * Runs the script itself, which empties the audit_master and audit_details tables.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class CcdaImportDuplicateCheckTest extends TestCase
{
    /** Well above what the test database hands out. */
    private const PID = 990000301;

    private string $sourcePath = '';

    protected function setUp(): void
    {
        $this->sourcePath = sys_get_temp_dir() . '/ccda-import-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->sourcePath);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->sourcePath);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
    }

    #[DataProvider('uncheckableFileProvider')]
    public function testSkipsAFileItCannotCheck(string $contents, string $reason): void
    {
        $this->assertSkipped($contents, $reason);
    }

    public function testSkipsADuplicateItCannotMove(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO patient_data (
                pid, fname, lname, dob, phone_home, street, city, state, postal_code
            )
            VALUES (
                ?,
                'Dupe',
                'Fixture',
                '1980-02-03',
                '5035550142',
                '1 Test Way',
                'Portland',
                'OR',
                '97201'
            )
            SQL,
            [self::PID]
        );
        // A file where the script expects its duplicates directory.
        (new Filesystem())->dumpFile($this->sourcePath . '/duplicates', '');

        $this->assertSkipped(
            <<<'XML'
            <ClinicalDocument xmlns="urn:hl7-org:v3">
              <recordTarget>
                <patientRole>
                  <addr>
                    <streetAddressLine>1 Test Way</streetAddressLine>
                    <city>Portland</city>
                    <state>OR</state>
                    <postalCode>97201</postalCode>
                  </addr>
                  <telecom value="tel:5035550142"/>
                  <patient>
                    <name><given>Dupe</given><family>Fixture</family></name>
                    <birthTime value="19800203"/>
                  </patient>
                </patientRole>
              </recordTarget>
            </ClinicalDocument>
            XML,
            'Failed to move file to: ' . $this->sourcePath . '/duplicates/patient.xml',
            ['--enableMoves=true']
        );
    }

    /**
     * @param list<string> $options
     */
    private function assertSkipped(string $contents, string $reason, array $options = []): void
    {
        $file = $this->sourcePath . '/patient.xml';
        (new Filesystem())->dumpFile($file, $contents);
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();

        $import = new Process([
            PHP_BINARY,
            $projectDir . '/contrib/util/ccda_import/import_ccda.php',
            '--sourcePath=' . $this->sourcePath,
            '--site=default',
            '--openemrPath=' . $projectDir,
            '--isDev=false',
            '--dedup=true',
            ...$options,
        ], $projectDir, ['OPENEMR_ENABLE_CCDA_IMPORT' => '1'], timeout: 120);
        $import->run();

        $output = $import->getOutput();
        $this->assertStringContainsString('Duplicate check failed. Skipping: ' . $file, $output);
        $this->assertStringContainsString($reason, $output);
        $this->assertStringNotContainsString('CCDA import failed', $output, 'the import did not start');
        $this->assertStringContainsString('Finished patients import: 0 imported, 1 failed', $output);
        $this->assertSame(1, $import->getExitCode(), $import->getErrorOutput());
        $this->assertFileExists($file);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function uncheckableFileProvider(): array
    {
        return [
            'no patient section' => ['<ClinicalDocument xmlns="urn:hl7-org:v3"/>', 'No <patientRole> section found.'],
            'no patient in the section' => [
                '<ClinicalDocument xmlns="urn:hl7-org:v3"><recordTarget><patientRole/></recordTarget></ClinicalDocument>',
                'No <patient> element found.',
            ],
            'no default namespace' => ['<ClinicalDocument/>', 'The document has no default XML namespace.'],
            'not XML' => ['not XML', 'The file is not valid XML.'],
        ];
    }
}
