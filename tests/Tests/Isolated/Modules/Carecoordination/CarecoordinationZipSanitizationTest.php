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
    private string $zipPath;

    /** @var list<string> */
    private array $omissions = [];

    protected function setUp(): void
    {
        $this->zipPath = dirname(__DIR__, 5) . '/carecoord-test-' . uniqid('', true) . '.zip';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->zipPath)) {
            unlink($this->zipPath);
        }
    }

    public function testCapsTheNumberOfPatients(): void
    {
        $zipPath = $this->zipPath;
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
        self::assertSame(['import/patient-000/ccda.xml'], $this->omissions);
    }

    public function testCapsDocumentsPerPatientWithoutCountingDirectoryEntries(): void
    {
        $zipPath = $this->zipPath;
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
        self::assertSame(['import/patient/ccda-000.xml'], $this->omissions);
    }

    public function testEmptyDirectoriesDoNotConsumePatientSlots(): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->zipPath, ZipArchive::CREATE));
        $zip->addFromString('import/real/ccda.xml', '<xml/>');
        for ($i = 0; $i < 500; $i++) {
            $zip->addEmptyDir('import/empty-' . $i);
        }
        $zip->close();

        self::assertContains('import/real/ccda.xml', $this->sanitizeAndReadNames($this->zipPath));
        self::assertSame([], $this->omissions);
    }

    /**
     * @return list<string>
     */
    private function sanitizeAndReadNames(string $zipPath): array
    {
        $controller = (new \ReflectionClass(\Carecoordination\Controller\CarecoordinationController::class))
            ->newInstanceWithoutConstructor();
        $sanitizeMethod = (new \ReflectionClass($controller))->getMethod('sanitizeZip');
        $this->omissions = $sanitizeMethod->invoke($controller, $zipPath);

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
