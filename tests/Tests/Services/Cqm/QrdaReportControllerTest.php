<?php

/**
 * A QRDA export holds only the reports that its own request made, and keeps only the zip.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cqm;

use LogicException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Cqm\QrdaControllers\QrdaReportController;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use ZipArchive;

final class QrdaReportControllerTest extends TestCase
{
    private const MEASURE = 'TestExportMeasure';
    private const OTHER_MEASURE = 'TestOtherExportMeasure';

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

    #[Test]
    public function anExportOfSeveralMeasuresKeepsEveryReport(): void
    {
        $pid = QueryUtils::fetchSingleValue('SELECT MIN(pid) AS pid FROM patient_data WHERE pubpid LIKE ?', 'pid', ['test-fixture%']);
        self::assertIsNumeric($pid);

        $names = $this->export((int) $pid, [self::MEASURE, self::OTHER_MEASURE]);

        self::assertCount(2, $names);
        self::assertSame([basename($names[0])], array_unique(array_map(basename(...), $names)));
        self::assertEqualsCanonicalizing([self::MEASURE, self::OTHER_MEASURE], array_map(dirname(...), $names));
    }

    #[Test]
    public function anXmlExportHoldsTheStylesheets(): void
    {
        $pid = QueryUtils::fetchSingleValue('SELECT MIN(pid) AS pid FROM patient_data WHERE pubpid LIKE ?', 'pid', ['test-fixture%']);
        self::assertIsNumeric($pid);

        $names = $this->export((int) $pid, [self::MEASURE], 'xml');

        self::assertContains('qrda.xsl', $names);
        self::assertContains('_narrative-block-attrs.xsl', $names);
    }

    #[Test]
    public function onlyTheZipIsLeftWhenAQrdaIIIDownloadStarts(): void
    {
        $controller = new class extends QrdaReportController {
            public string $zipPath = '';

            public function getCategoryIIIReport(mixed $pid, mixed $measures, mixed $options = []): string
            {
                return '<ClinicalDocument/>';
            }

            protected function streamZipDownload(string $filename, string $file_path): never
            {
                $this->zipPath = $file_path;
                throw new LogicException('Stop before the download ends the process');
            }
        };

        try {
            $controller->downloadQrdaIII([1, 2], [self::MEASURE]);
        } catch (LogicException) {
            // The zip is ready, and the download would start here.
        }

        self::assertFileExists($controller->zipPath);
        self::assertSame([$controller->zipPath], $this->contentsOf(dirname($controller->zipPath)));
    }

    /**
     * @return list<string>
     */
    private function contentsOf(string $path): array
    {
        return array_keys(iterator_to_array(Finder::create()->in($path)));
    }

    /**
     * @return list<string>
     */
    private function export(int $pid, mixed $measures, string $type = 'html'): array
    {
        $controller = new class extends QrdaReportController {
            public function getCategoryIReport(mixed $pid, mixed $measures, mixed $type = 'xml', mixed $options = []): string
            {
                return '<ClinicalDocument/>';
            }
        };
        $directory = $this->makeDirectory();
        $path = $controller->buildQrdaIZip($directory, [$pid], $measures, $type);
        self::assertStringStartsWith($directory->path . '/', $path);
        self::assertSame([$path], $this->contentsOf($directory->path));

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
