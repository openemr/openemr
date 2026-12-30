<?php

/**
 * Isolated tests for the QDM model class generator
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cqm;

use OpenEMR\Cqm\Generator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratorTest extends TestCase
{
    private Filesystem $filesystem;
    private string $outputDir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->outputDir = $this->filesystem->tempnam(sys_get_temp_dir(), 'qdm-generator-');
        $this->filesystem->remove($this->outputDir);
        $this->filesystem->mkdir($this->outputDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->outputDir);
    }

    public function testGeneratesStrictTypedClassesIntoOutputDir(): void
    {
        (new Generator(outputDir: $this->outputDir))->execute();

        $classFiles = glob($this->outputDir . '/Qdm/*.php');
        $this->assertIsArray($classFiles);
        $this->assertNotEmpty($classFiles);
        foreach ($classFiles as $classFile) {
            $this->assertStringStartsWith(
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace OpenEMR\\Cqm\\Qdm;\n",
                $this->filesystem->readFile($classFile),
                basename($classFile),
            );
        }
        $this->assertFileExists($this->outputDir . '/hqmfOid_to_datatype_map.json');
    }
}
