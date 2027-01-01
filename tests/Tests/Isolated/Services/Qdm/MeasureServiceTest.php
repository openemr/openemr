<?php

/**
 * MeasureService::fetchMeasureJson() fails loudly on a missing or malformed
 * measure file instead of handing QRDA exports a null measure.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Qdm;

use OpenEMR\Services\Qdm\MeasureService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class MeasureServiceTest extends TestCase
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

    public function testDecodesMeasureFile(): void
    {
        $this->writeMeasure('{"hqmf_id": "abc", "hqmf_set_id": "def"}');

        $this->assertSame(
            ['hqmf_id' => 'abc', 'hqmf_set_id' => 'def'],
            MeasureService::fetchMeasureJson($this->measureDir),
        );
    }

    public function testReturnsRawTextWhenNotDecoding(): void
    {
        $this->writeMeasure('{"hqmf_id": "abc"}');

        $this->assertSame('{"hqmf_id": "abc"}', MeasureService::fetchMeasureJson($this->measureDir, false));
    }

    public function testFetchAllMeasuresArrayDecodesEachMeasure(): void
    {
        $this->writeMeasure('{"hqmf_id": "abc"}');

        $this->assertSame([['hqmf_id' => 'abc']], MeasureService::fetchAllMeasuresArray([$this->measureDir]));
    }

    public function testMissingMeasureFileThrows(): void
    {
        $this->expectException(IOException::class);

        MeasureService::fetchMeasureJson($this->measureDir);
    }

    public function testInvalidJsonThrows(): void
    {
        $this->writeMeasure('{"hqmf_id": ');

        $this->expectException(\JsonException::class);

        MeasureService::fetchMeasureJson($this->measureDir);
    }

    public function testScalarJsonThrows(): void
    {
        $this->writeMeasure('null');

        $this->expectException(\UnexpectedValueException::class);

        MeasureService::fetchMeasureJson($this->measureDir);
    }

    private function writeMeasure(string $json): void
    {
        $this->filesystem->dumpFile($this->measureDir . '/' . basename($this->measureDir) . '.json', $json);
    }
}
