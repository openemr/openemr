<?php

/**
 * A QRDA I export holds only the reports that its own request made.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cqm;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Cqm\QrdaControllers\QrdaReportController;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class QrdaReportControllerTest extends TestCase
{
    private const MEASURE = 'TestExportMeasure';

    private FixtureManager $fixtureManager;

    /** @var list<TemporaryDirectory> */
    private array $directories = [];

    private mixed $savedSiteDirectory = null;

    protected function setUp(): void
    {
        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        // The export also saves reports in the site's documents, so give it a site directory of its own.
        $globals = OEGlobalsBag::getInstance();
        $this->savedSiteDirectory = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', $this->makeDirectory()->path);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', $this->savedSiteDirectory);
        $this->fixtureManager->removePatientFixtures();
        foreach ($this->directories as $directory) {
            $directory->remove();
        }
    }

    #[Test]
    #[DataProvider('measuresProvider')]
    public function eachExportHoldsOnlyItsOwnPatient(mixed $measures): void
    {
        $pids = QueryUtils::fetchTableColumn(
            'SELECT pid FROM patient_data WHERE pubpid LIKE ? ORDER BY pid LIMIT 2',
            'pid',
            ['test-fixture%']
        );
        self::assertCount(2, $pids);

        // Both exports run within the same moment, and the first is still open when the second starts.
        $exports = [];
        foreach ($pids as $pid) {
            self::assertIsNumeric($pid);
            $exports[(int) $pid] = $this->export((int) $pid, $measures);
        }

        foreach ($exports as $pid => $names) {
            self::assertCount(1, $names);
            self::assertStringStartsWith($pid . '_', $names[0]);
        }
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function measuresProvider(): array
    {
        return [
            'one measure' => [[self::MEASURE]],
            'all measures' => ['all'],
        ];
    }

    /**
     * @return list<string>
     */
    private function export(int $pid, mixed $measures): array
    {
        $controller = new class extends QrdaReportController {
            public function getCategoryIReport(mixed $pid, mixed $measures, mixed $type = 'xml', mixed $options = []): string
            {
                return '<ClinicalDocument/>';
            }
        };
        $directory = $this->makeDirectory();
        $path = $controller->buildQrdaIZip($directory, [$pid], $measures, 'html');
        self::assertStringStartsWith($directory->path . '/', $path);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    private function makeDirectory(): TemporaryDirectory
    {
        $directory = TemporaryDirectory::create('openemr_test_');
        $this->directories[] = $directory;

        return $directory;
    }
}
