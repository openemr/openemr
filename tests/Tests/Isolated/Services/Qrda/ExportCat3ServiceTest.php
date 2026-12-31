<?php

/**
 * ExportCat3Service::export() leaves out a measure whose definition cannot
 * be read, so the other measures in a QRDA III export still calculate.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Qrda;

use OpenEMR\Services\Qdm\CqmCalculator;
use OpenEMR\Services\Qdm\Interfaces\QdmRequestInterface;
use OpenEMR\Services\Qdm\QdmBuilder;
use OpenEMR\Services\Qrda\ExportCat3Service;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ExportCat3ServiceTest extends TestCase
{
    private Filesystem $filesystem;
    private string $measureDir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->measureDir = $this->filesystem->tempnam(sys_get_temp_dir(), 'measure');
        $this->filesystem->remove($this->measureDir);
        $this->filesystem->mkdir($this->measureDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->measureDir);
    }

    #[DataProvider('unreadableDefinitionProvider')]
    public function testExportSkipsUnreadableMeasureDefinition(?string $json): void
    {
        if ($json !== null) {
            $this->filesystem->dumpFile($this->measureDir . '/' . basename($this->measureDir) . '.json', $json);
        }
        $builder = $this->createStub(QdmBuilder::class);
        $builder->method('build')->willReturn([]);
        $service = new ExportCat3Service(
            $builder,
            $this->createStub(CqmCalculator::class),
            $this->createStub(QdmRequestInterface::class),
        );

        $this->assertSame([], $service->export([$this->measureDir], true));
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadableDefinitionProvider(): array
    {
        return [
            'missing file' => [null],
            'invalid JSON' => ['{"hqmf_id": '],
            'scalar JSON' => ['null'],
        ];
    }
}
