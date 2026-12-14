<?php

/**
 * Isolated tests for Carecoordination ZIP sanitization.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR
 * @copyright Copyright (c) 2026 OpenEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\Carecoordination;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 5) . '/interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/CarecoordAuthzTrait.php';
require_once dirname(__DIR__, 5) . '/interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/CarecoordinationController.php';

#[Group('isolated')]
final class CarecoordinationZipSanitizationTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openemr-carecoord-zip-' . uniqid('', true);
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir);
    }

    public function testCapsTheNumberOfPatients(): void
    {
        $zipPath = $this->tmpDir . '/patients.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE));
        for ($i = 0; $i <= 500; $i++) {
            $zip->addFromString(sprintf('import/patient-%03d/ccda.xml', $i), '<xml/>');
        }
        $zip->close();

        $xmlEntries = array_values(array_filter(
            $this->sanitizeAndReadNames($zipPath),
            static fn(string $name): bool => str_ends_with($name, '.xml')
        ));

        self::assertCount(500, $xmlEntries);
        $patientNames = array_map(static fn(string $name): string => explode('/', $name)[1], $xmlEntries);
        self::assertCount(500, array_unique($patientNames));
    }

    public function testCapsDocumentsPerPatientWithoutCountingDirectoryEntries(): void
    {
        $zipPath = $this->tmpDir . '/documents.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE));
        $zip->addEmptyDir('import/patient');
        for ($i = 0; $i <= 500; $i++) {
            $zip->addFromString(sprintf('import/patient/ccda-%03d.xml', $i), '<xml/>');
        }
        $zip->close();

        $names = $this->sanitizeAndReadNames($zipPath);
        $xmlEntries = array_filter($names, static fn(string $name): bool => str_ends_with($name, '.xml'));

        self::assertCount(500, $xmlEntries);
        self::assertContains('import/patient/', $names);
    }

    /**
     * @return list<string>
     */
    private function sanitizeAndReadNames(string $zipPath): array
    {
        $controller = (new \ReflectionClass(\Carecoordination\Controller\CarecoordinationController::class))
            ->newInstanceWithoutConstructor();
        $sanitizeMethod = (new \ReflectionClass($controller))->getMethod('sanitizeZip');
        $sanitizeMethod->invoke($controller, $zipPath);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false) {
                $names[] = $name;
            }
        }
        $zip->close();

        return $names;
    }
}
