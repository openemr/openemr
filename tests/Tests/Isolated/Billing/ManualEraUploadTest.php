<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\ManualEraUpload;
use PHPUnit\Framework\TestCase;

final class ManualEraUploadTest extends TestCase
{
    public function testNativeParsingUsesTheSameBytesEvenIfTheOriginalIsReplaced(): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'era-test-');
        self::assertIsString($archive);
        try {
            file_put_contents($archive, 'first remittance');
            $digest = hash('sha256', 'first remittance');
            $copy = ManualEraUpload::openReviewedCopy($archive, $digest);
            self::assertNotNull($copy);
            try {
                file_put_contents($archive, 'second remittance');
                self::assertSame('first remittance', file_get_contents($copy['path']));
                self::assertNull(ManualEraUpload::openReviewedCopy($archive, $digest));
                self::assertNull(ManualEraUpload::openReviewedCopy($archive, ''));
            } finally {
                fclose($copy['stream']);
            }
        } finally {
            unlink($archive);
        }
    }

    public function testReplacedPostingOriginalCanBeReviewedWithoutRewritingHistory(): void
    {
        $site = sys_get_temp_dir() . '/manual-era-' . bin2hex(random_bytes(8));
        $era = $site . '/documents/era';
        $history = $site . '/documents/edi/history/f835';
        $stem = '20261201_123_PAYER';
        $posting = "$era/$stem.edi";
        $copy = "$history/$stem.835";
        $upload = "$site/upload";
        mkdir($era, 0700, true);
        mkdir($history, 0700, true);
        try {
            file_put_contents($copy, 'previous');
            file_put_contents($posting, 'replacement');
            file_put_contents($upload, 'previous');
            self::assertNull(ManualEraUpload::archiveForSite($site, $stem, $upload)['digest']);
            file_put_contents($upload, 'replacement');
            self::assertSame(hash('sha256', 'replacement'), ManualEraUpload::archiveForSite($site, $stem, $upload)['digest']);
            self::assertSame('previous', file_get_contents($copy));
            self::assertSame('replacement', file_get_contents($posting));
        } finally {
            unlink($upload);
            unlink($posting);
            unlink($copy);
            foreach ([$era, $history, dirname($history), dirname($history, 2), dirname($era), $site] as $directory) {
                rmdir($directory);
            }
        }
    }

    public function testRetryCompletesMissingCopyAndKeepsExistingOriginal(): void
    {
        $dir = sys_get_temp_dir() . '/manual-era-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            $upload = $dir . '/upload';
            $original = $dir . '/original.edi';
            $history = $dir . '/history.835';
            file_put_contents($upload, 'original bytes');
            $digest = hash('sha256', 'original bytes');
            self::assertSame($digest, ManualEraUpload::archive($upload, [$original]));
            self::assertSame($digest, ManualEraUpload::archive($upload, [$original, $history]));
            self::assertSame($digest, ManualEraUpload::archive($upload, [$original, $history]));
            file_put_contents($upload, 'different bytes');
            self::assertNull(ManualEraUpload::archive($upload, [$original, $history]));
            self::assertSame($digest, hash_file('sha256', $original));
            self::assertSame($digest, hash_file('sha256', $history));
        } finally {
            foreach ([$upload, $original, $history] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
    }
}
