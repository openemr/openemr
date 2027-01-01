<?php

/**
 * The WENO log import saves a prescription whose substitution wording it doesn't recognize
 * as "not stated," and the Sync Report says so.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Rx\Weno;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\WenoModule\Services\LogImportBuild;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LogImportSubstitutionTest extends TestCase
{
    private const MESSAGE_ID = 'log-import-substitution-test-';

    private string $csv = '';

    public static function setUpBeforeClass(): void
    {
        // The module is not registered with the autoloader unless a site enables it.
        $services = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-weno/src/Services/';
        foreach (['WenoLogService', 'LogDataInsert', 'LogImportBuild'] as $class) {
            if (!class_exists('OpenEMR\\Modules\\WenoModule\\Services\\' . $class)) {
                require_once $services . $class . '.php';
            }
        }
    }

    protected function setUp(): void
    {
        // A temporary table stands in for the module's log table, which only exists where the module is
        // installed. WenoLogService adds data_in_context itself when the installed schema lacks it.
        $installed = QueryUtils::fetchRecords(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'weno_download_log' AND COLUMN_NAME = 'data_in_context'"
        ) !== [];
        QueryUtils::sqlStatementThrowException(
            'CREATE TEMPORARY TABLE weno_download_log (id INT AUTO_INCREMENT PRIMARY KEY, value VARCHAR(63) NOT NULL,'
            . ' status VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'
            . ($installed ? ', data_in_context TEXT' : '') . ')'
        );
        $this->csv = (new Filesystem())->tempnam(sys_get_temp_dir(), 'weno');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->csv);
        QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS weno_download_log');
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM prescriptions WHERE indication LIKE ?',
            [self::MESSAGE_ID . '%']
        );
    }

    #[Test]
    public function unrecognizedWordingIsSavedAsNotStatedAndReported(): void
    {
        $this->assertTrue($this->import(['Allowed', 'Not Allowed', '', 'Permitted']));

        $this->assertSame(['1', '2', '0', '0'], $this->savedSubstitutes());
        $this->assertSame(
            'Synced 4 new 0 updated prescriptions. Prescriptions with an unrecognized substitution value: 1.',
            $this->syncReport()
        );
    }

    #[Test]
    public function recognizedWordingAddsNothingToTheReport(): void
    {
        $this->assertTrue($this->import(['Allowed', 'Not Allowed', '']));

        $this->assertSame('Synced 3 new 0 updated prescriptions.', $this->syncReport());
    }

    /**
     * @param list<string> $substitutions one prescription is imported for each
     */
    private function import(array $substitutions): bool|string
    {
        // The import skips the three lines above the prescriptions.
        $lines = "WENO\nreport\nheader\n";
        foreach ($substitutions as $i => $substitution) {
            $row = array_fill(0, 23, '');
            $row[0] = $row[16] = '2026-12-01 10:00:00';
            $row[1] = 'ID:999999:1';
            $row[2] = 'P1:L1';
            $row[4] = self::MESSAGE_ID . $i;
            $row[11] = 'Synthetic drug';
            $row[14] = $substitution;
            $row[18] = '30';
            $row[22] = '1';
            $lines .= implode(',', $row) . "\n";
        }
        (new Filesystem())->dumpFile($this->csv, $lines);

        $import = new LogImportBuild();
        $import->rxsynclog = $this->csv;
        return $import->buildPrescriptionInserts();
    }

    /**
     * @return list<string>
     */
    private function savedSubstitutes(): array
    {
        $saved = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT substitute FROM prescriptions WHERE indication LIKE ? ORDER BY indication',
                [self::MESSAGE_ID . '%']
            ) as $row
        ) {
            $value = $row['substitute'] ?? null;
            $saved[] = is_scalar($value) ? (string) $value : 'null';
        }
        return $saved;
    }

    private function syncReport(): mixed
    {
        return QueryUtils::fetchSingleValue(
            "SELECT status FROM weno_download_log WHERE value = 'Sync Report' ORDER BY id DESC LIMIT 1",
            'status'
        );
    }
}
