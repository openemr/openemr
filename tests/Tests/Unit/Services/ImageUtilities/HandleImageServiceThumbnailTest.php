<?php

/**
 * Tests that document thumbnailing is driven through the bundled, restrictive
 * ImageMagick configuration rather than whatever the host ships.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Services\ImageUtilities;

use OpenEMR\Services\ImageUtilities\HandleImageService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($policy), 'the bundled policy must be well-formed XML');
        $xpath = new \DOMXPath($dom);

        // The PostScript family and remote-fetch coders are not needed for
        // thumbnailing and must be denied by an *active* policy element (parsing
        // the XML rather than matching text so a commented-out or re-rights'd
        // rule cannot satisfy the assertion).
        foreach (['PS', 'EPS', 'URL', 'HTTPS', 'MSL', 'MVG'] as $coder) {
            $this->assertActivePolicy(
                $xpath,
                'coder',
                $coder,
                'none',
                "coder $coder should be denied by an active policy element"
            );
        }

        // Indirect reads are denied.
        $this->assertActivePolicy(
            $xpath,
            'path',
            '@*',
            'none',
            'indirect file reads must be denied by an active policy element'
        );

        // PDF preview is a documented feature, so the PDF coder stays enabled.
        $this->assertActivePolicy(
            $xpath,
            'coder',
            'PDF',
            'read|write',
            'the PDF coder must remain enabled for document preview'
        );
    }

    /**
     * Assert that exactly one active <policy> element carries the given domain,
     * pattern and rights.
     */
    private function assertActivePolicy(
        \DOMXPath $xpath,
        string $domain,
        string $pattern,
        string $rights,
        string $message
    ): void {
        $query = sprintf(
            '/policymap/policy[@domain=%s and @pattern=%s and @rights=%s]',
            $this->xpathLiteral($domain),
            $this->xpathLiteral($pattern),
            $this->xpathLiteral($rights)
        );
        $matches = $xpath->query($query);
        $this->assertInstanceOf(\DOMNodeList::class, $matches);
        $this->assertSame(1, $matches->length, $message);
    }

    /**
     * Quote an arbitrary string for use as an XPath 1.0 string literal.
     */
    private function xpathLiteral(string $value): string
    {
        if (!str_contains($value, "'")) {
            return "'" . $value . "'";
        }
        if (!str_contains($value, '"')) {
            return '"' . $value . '"';
        }
        $parts = explode("'", $value);
        return 'concat(' . implode(", \"'\", ", array_map(static fn($p): string => "'" . $p . "'", $parts)) . ')';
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

    public function testThumbnailProcessCarriesAnExplicitTimeout(): void
    {
        $process = $this->service->buildThumbnailProcess('/tmp/source.pdf', '/tmp/dest.jpg');
        $timeout = $process->getTimeout();

        // An explicit budget is set, and it is at least the configuration's own
        // time limit so a long-but-allowed conversion is not cut short by the
        // process wrapper's default deadline.
        $this->assertNotNull($timeout);
        $this->assertGreaterThanOrEqual(120.0, $timeout);
    }

    public function testGenerateThumbnailReportsFailureWithoutThrowing(): void
    {
        // A source that cannot be converted (and, in environments without the
        // binary, a process that cannot start) must surface as a plain false so
        // callers keep their existing "no thumbnail produced" handling instead
        // of propagating an exception.
        $destination = sys_get_temp_dir() . '/oe-thumb-test-' . getmypid() . '.jpg';
        @unlink($destination);

        $result = $this->service->generateDocumentThumbnail('/nonexistent/source/file.pdf', $destination);

        $this->assertFalse($result);
        $this->assertFileDoesNotExist($destination);
    }

    public function testGenerateThumbnailRemovesAPartialDestinationWhenTheProcessFails(): void
    {
        // When the process is stopped before it finishes, any half-written
        // destination file must not be left behind for a caller to pick up and
        // cache as a finished preview. Drive that through a process that is
        // guaranteed to exceed its deadline on every host (a short PHP sleep
        // against a tiny timeout), independent of whether ImageMagick is
        // installed.
        $destination = sys_get_temp_dir() . '/oe-thumb-partial-' . getmypid() . '.jpg';
        file_put_contents($destination, 'half-written preview');
        $this->assertFileExists($destination);

        $service = new class extends HandleImageService {
            public function buildThumbnailProcess(string $sourcePath, string $destinationPath): Process
            {
                $process = new Process([PHP_BINARY, '-r', 'usleep(2000000);']);
                $process->setTimeout(0.05);
                return $process;
            }
        };

        $result = $service->generateDocumentThumbnail('/tmp/source.pdf', $destination);

        $this->assertFalse($result);
        $this->assertFileDoesNotExist($destination);
    }

    public function testGenerateThumbnailRemovesTheOutputWhenTheProcessExitsUnsuccessfully(): void
    {
        // A converter that exits with a nonzero status but still leaves a
        // (partial) file behind must be reported as a failed conversion and
        // the file removed, so a half-written preview is never taken for a
        // finished one. Drive a process that writes the destination and then
        // exits nonzero, without throwing.
        $destination = sys_get_temp_dir() . '/oe-thumb-nonzero-' . getmypid() . '.jpg';
        @unlink($destination);

        $service = new class extends HandleImageService {
            public function buildThumbnailProcess(string $sourcePath, string $destinationPath): Process
            {
                $code = sprintf('file_put_contents(%s, "partial"); exit(3);', var_export($destinationPath, true));
                return new Process([PHP_BINARY, '-r', $code]);
            }
        };

        $result = $service->generateDocumentThumbnail('/tmp/source.pdf', $destination);

        $this->assertFalse($result);
        $this->assertFileDoesNotExist($destination);
    }

    public function testPublishLeavesAnExistingPreviewWhenConversionFails(): void
    {
        // A preview already published at the destination (for example by a
        // concurrent request for the same document) must survive a conversion
        // that fails here: this attempt only ever cleans up its own working
        // file. Drive the failure through a process that exceeds a tiny
        // deadline, independent of whether ImageMagick is installed.
        $dir = sys_get_temp_dir() . '/oe-publish-fail-' . getmypid();
        mkdir($dir);
        $destination = $dir . '/doc_converted.jpg';
        file_put_contents($destination, 'already-published preview');

        $service = new class extends HandleImageService {
            public function buildThumbnailProcess(string $sourcePath, string $destinationPath): Process
            {
                $process = new Process([PHP_BINARY, '-r', 'usleep(2000000);']);
                $process->setTimeout(0.05);
                return $process;
            }
        };

        $result = $service->publishDocumentThumbnail('/tmp/source.pdf', $destination);

        $this->assertFalse($result);
        $this->assertFileExists($destination);
        $this->assertSame('already-published preview', file_get_contents($destination));
        // No working file is left behind in the directory.
        $this->assertSame([$destination], glob($dir . '/*'));

        unlink($destination);
        rmdir($dir);
    }

    public function testPublishMovesThePreviewIntoPlaceOnSuccess(): void
    {
        // On a successful conversion the working file is moved into the
        // destination and no temporary file is left behind.
        $dir = sys_get_temp_dir() . '/oe-publish-ok-' . getmypid();
        mkdir($dir);
        $destination = $dir . '/doc_converted.jpg';
        $this->assertFileDoesNotExist($destination);

        $service = new class extends HandleImageService {
            public function generateDocumentThumbnail(string $sourcePath, string $destinationPath): bool
            {
                file_put_contents($destinationPath, 'freshly produced preview');
                return true;
            }
        };

        $result = $service->publishDocumentThumbnail('/tmp/source.pdf', $destination);

        $this->assertTrue($result);
        $this->assertFileExists($destination);
        $this->assertSame('freshly produced preview', file_get_contents($destination));
        $this->assertSame([$destination], glob($dir . '/*'));

        unlink($destination);
        rmdir($dir);
    }
}
