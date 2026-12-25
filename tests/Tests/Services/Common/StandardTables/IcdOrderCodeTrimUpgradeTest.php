<?php

/**
 * The 8.7.0 upgrade cleans ICD-10 rows that icd_import() stored before #15254
 * with the order files' padding and CRLF line endings, and undots 3-character
 * codes such as I10 that the padding had formatted as "I10." (#15222).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\StandardTables;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

final class IcdOrderCodeTrimUpgradeTest extends TestCase
{
    private const UPGRADE_FILE = '8_6_0-to-8_7_0_upgrade.sql';

    /** The line ending the CMS order files use, which icd_import() kept on long_desc. */
    private const CRLF = "\r\n";

    /** A revision no real release uses, so cleanup removes only the fixture rows. */
    private int $dxRevision;
    private int $pcsRevision;

    protected function setUp(): void
    {
        $this->dxRevision = self::revisionAbove('SELECT COALESCE(MAX(`revision`), 0) AS rev FROM `icd10_dx_order_code`');
        $this->pcsRevision = self::revisionAbove('SELECT COALESCE(MAX(`revision`), 0) AS rev FROM `icd10_pcs_order_code`');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `icd10_dx_order_code` WHERE `revision` = ?', [$this->dxRevision]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `icd10_pcs_order_code` WHERE `revision` = ?', [$this->pcsRevision]);
    }

    public function testUpgradeCleansRowsLoadedWithPadding(): void
    {
        // As icd_import() stored them before #15254: fixed-width fields with their blanks, and the line's CRLF on long_desc.
        $this->insertDx('A00    ', 'A00.    ', 'Cholera' . str_repeat(' ', 53), 'Cholera' . self::CRLF);
        $this->insertDx('A001   ', 'A00.1  ', 'Cholera due to Vibrio cholerae 01, biovar eltor' . str_repeat(' ', 12), 'Cholera due to Vibrio cholerae 01, biovar eltor' . self::CRLF);
        $this->insertDx('S27322A', 'S27.322A', 'Contusion of lung, bilateral, initial encounter', 'Contusion of lung, bilateral, initial encounter for closed injury' . self::CRLF);
        $this->insertPcs('0016070', 'Bypass Cerebral Ventricle to Nasopharynx with Autologous Tissue Substitute, Open Approach' . self::CRLF);

        $this->runUpgradeBlock('#IfTable icd10_dx_order_code');
        $this->runUpgradeBlock('#IfTable icd10_pcs_order_code');
        // Safe to run again.
        $this->runUpgradeBlock('#IfTable icd10_dx_order_code');
        $this->runUpgradeBlock('#IfTable icd10_pcs_order_code');

        $this->assertSame(
            [
                ['dx_code' => 'A00', 'formatted_dx_code' => 'A00', 'short_desc' => 'Cholera', 'long_desc' => 'Cholera'],
                ['dx_code' => 'A001', 'formatted_dx_code' => 'A00.1', 'short_desc' => 'Cholera due to Vibrio cholerae 01, biovar eltor', 'long_desc' => 'Cholera due to Vibrio cholerae 01, biovar eltor'],
                ['dx_code' => 'S27322A', 'formatted_dx_code' => 'S27.322A', 'short_desc' => 'Contusion of lung, bilateral, initial encounter', 'long_desc' => 'Contusion of lung, bilateral, initial encounter for closed injury'],
            ],
            QueryUtils::fetchRecords(
                'SELECT `dx_code`, `formatted_dx_code`, `short_desc`, `long_desc` FROM `icd10_dx_order_code` WHERE `revision` = ? ORDER BY `dx_id`',
                [$this->dxRevision],
            ),
        );
        $this->assertSame(
            [['pcs_code' => '0016070', 'long_desc' => 'Bypass Cerebral Ventricle to Nasopharynx with Autologous Tissue Substitute, Open Approach']],
            QueryUtils::fetchRecords(
                'SELECT `pcs_code`, `long_desc` FROM `icd10_pcs_order_code` WHERE `revision` = ?',
                [$this->pcsRevision],
            ),
        );
    }

    public function testUpgradeUndotsCustomCodesWithoutCollisions(): void
    {
        $icd10 = QueryUtils::fetchSingleValue('SELECT `ct_id` FROM `code_types` WHERE `ct_key` = ?', 'ct_id', ['ICD10']);
        $this->assertIsNumeric($icd10);
        $icd10 = (int) $icd10;
        // ICD-10-CM codes start with a letter, so these fixture codes cannot collide with real ones.
        $fixtures = ['0Z2.', '0Z3.', '0Z3', '0Z4.   ', '0Z0.1', '0Z5.', '0Z5.'];
        try {
            foreach ($fixtures as $code) {
                QueryUtils::sqlInsert(
                    'INSERT INTO `codes` (`code_text`, `code`, `code_type`, `modifier`, `fee`, `active`) VALUES (?, ?, ?, ?, ?, ?)',
                    ['fixture ' . $code, $code, $icd10, '', 10, 0],
                );
            }

            $this->runUpgradeBlock('#IfRow code_types ct_key ICD10');
            // Safe to run again.
            $this->runUpgradeBlock('#IfRow code_types ct_key ICD10');

            $this->assertSame(
                [
                    ['code_text' => 'fixture 0Z2.', 'code' => '0Z2'],
                    // An undotted row already exists, so the dotted one is left alone.
                    ['code_text' => 'fixture 0Z3.', 'code' => '0Z3.'],
                    ['code_text' => 'fixture 0Z3', 'code' => '0Z3'],
                    ['code_text' => 'fixture 0Z4.   ', 'code' => '0Z4'],
                    ['code_text' => 'fixture 0Z0.1', 'code' => '0Z0.1'],
                    // Two dotted twins would become identical rows, so both are left alone.
                    ['code_text' => 'fixture 0Z5.', 'code' => '0Z5.'],
                    ['code_text' => 'fixture 0Z5.', 'code' => '0Z5.'],
                ],
                QueryUtils::fetchRecords(
                    'SELECT `code_text`, `code` FROM `codes` WHERE `code_type` = ? AND `code_text` LIKE ? ORDER BY `id`',
                    [$icd10, 'fixture %'],
                ),
            );
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `codes` WHERE `code_type` = ? AND `code_text` LIKE ?', [$icd10, 'fixture %']);
        }
    }

    private function insertDx(string $code, string $formatted, string $short, string $long): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `icd10_dx_order_code` (`dx_code`, `formatted_dx_code`, `valid_for_coding`, `short_desc`, `long_desc`, `active`, `revision`) VALUES (?, ?, ?, ?, ?, 0, ?)',
            [$code, $formatted, '1', $short, $long, $this->dxRevision],
        );
    }

    private function insertPcs(string $code, string $long): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `icd10_pcs_order_code` (`pcs_code`, `valid_for_coding`, `long_desc`, `active`, `revision`) VALUES (?, ?, ?, 0, ?)',
            [$code, '1', $long, $this->pcsRevision],
        );
    }

    /** Runs one block of the upgrade file, as written there, through SQLUpgradeService. */
    private function runUpgradeBlock(string $guard): void
    {
        $lines = file(dirname(__DIR__, 5) . '/sql/' . self::UPGRADE_FILE, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $start = array_search($guard, $lines, true);
        $this->assertIsInt($start, 'the block is in the upgrade file');
        $end = array_search('#EndIf', array_slice($lines, $start, null, true), true);
        $this->assertIsInt($end);
        $dir = sys_get_temp_dir() . '/openemr-upgrade-block-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($dir));
        try {
            file_put_contents("$dir/block.sql", implode("\n", array_slice($lines, $start, $end - $start + 1)) . "\n");
            $upgrade = new SQLUpgradeService();
            $upgrade->setRenderOutputToScreen(false);
            $upgrade->setThrowExceptionOnError(true);
            $upgrade->upgradeFromSqlFile('block.sql', $dir);
        } finally {
            if (is_file("$dir/block.sql")) {
                unlink("$dir/block.sql");
            }
            rmdir($dir);
        }
    }

    private static function revisionAbove(string $maxRevisionSql): int
    {
        $max = QueryUtils::fetchSingleValue($maxRevisionSql, 'rev');
        return (is_numeric($max) ? (int) $max : 0) + 1000;
    }
}
