<?php

/**
 * Tests that document thumbnailing is driven through the bundled, restrictive
 * ImageMagick configuration rather than whatever the host ships.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Services\ImageUtilities;

use OpenEMR\Services\ImageUtilities\HandleImageService;
use PHPUnit\Framework\TestCase;

final class HandleImageServiceThumbnailTest extends TestCase
{
    private HandleImageService $service;

    protected function setUp(): void
    {
        $this->service = new HandleImageService();
    }

    public function testBundledConfigDirectoryHoldsPolicy(): void
    {
        $dir = $this->service->getImageMagickConfigPath();
        $this->assertDirectoryExists($dir);
        $this->assertFileExists($dir . '/policy.xml');
    }

    public function testPolicyDeniesScriptingCodersButKeepsPdf(): void
    {
        $policy = file_get_contents($this->service->getImageMagickConfigPath() . '/policy.xml');
        $this->assertNotFalse($policy);

        // The PostScript family and remote-fetch coders are the dangerous
        // surface and must be denied.
        foreach (['PS', 'EPS', 'URL', 'HTTPS', 'MSL', 'MVG'] as $coder) {
            $this->assertMatchesRegularExpression(
                '/<policy\s+domain="coder"\s+rights="none"\s+pattern="' . preg_quote($coder, '/') . '"\s*\/>/',
                $policy,
                "coder $coder should be denied by the bundled policy"
            );
        }

        // Indirect reads are denied.
        $this->assertStringContainsString('domain="path"', $policy);
        $this->assertStringContainsString('pattern="@*"', $policy);

        // PDF preview is a documented feature, so the PDF coder stays enabled.
        $this->assertMatchesRegularExpression(
            '/<policy\s+domain="coder"\s+rights="read\|write"\s+pattern="PDF"\s*\/>/',
            $policy,
            'the PDF coder must remain enabled for document preview'
        );
    }

    public function testThumbnailProcessRunsConvertWithExpectedArguments(): void
    {
        $process = $this->service->buildThumbnailProcess('/tmp/source.pdf', '/tmp/dest.jpg');
        $commandLine = $process->getCommandLine();

        $this->assertStringContainsString('convert', $commandLine);
        $this->assertStringContainsString('-density', $commandLine);
        $this->assertStringContainsString('200', $commandLine);
        $this->assertStringContainsString('-append', $commandLine);
        $this->assertStringContainsString('-resize', $commandLine);
        $this->assertStringContainsString('850', $commandLine);
        $this->assertStringContainsString('source.pdf', $commandLine);
        $this->assertStringContainsString('dest.jpg', $commandLine);
    }

    public function testThumbnailProcessPointsImageMagickAtTheBundledConfig(): void
    {
        $process = $this->service->buildThumbnailProcess('/tmp/source.pdf', '/tmp/dest.jpg');
        $env = $process->getEnv();

        $this->assertArrayHasKey('MAGICK_CONFIGURE_PATH', $env);
        $configPath = $env['MAGICK_CONFIGURE_PATH'];
        $this->assertIsString($configPath);
        $this->assertSame($this->service->getImageMagickConfigPath(), $configPath);
        $this->assertFileExists($configPath . '/policy.xml');
    }
}
