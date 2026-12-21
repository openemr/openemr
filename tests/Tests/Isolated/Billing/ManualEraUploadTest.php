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
    public function testOnlyCompleteParsedUploadsArePublished(): void
    {
        $upload = tempnam(sys_get_temp_dir(), 'era-upload-');
        self::assertIsString($upload);
        $original = $upload . '.edi';
        $history = $upload . '.history';
        try {
            file_put_contents($upload, 'complete remittance');
            self::assertNull(ManualEraUpload::archiveParsed($upload, 'incomplete', 1, $original, $history));
            self::assertNull(ManualEraUpload::archiveParsed($upload, '', 0, $original, $history));
            self::assertFileDoesNotExist($original);
            self::assertFileDoesNotExist($history);
            $review = ManualEraUpload::archiveParsed($upload, '', 1, $original, $history);
            self::assertNotNull($review);
            try {
                self::assertSame(hash_file('sha256', $upload), $review['digest']);
                foreach ([$original, $history, $review['path']] as $file) {
                    self::assertSame('complete remittance', file_get_contents($file));
                }
            } finally {
                fclose($review['stream']);
            }
        } finally {
            foreach ([$original, $history, $upload] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testHistoryCollisionKeepsNewUploadOutOfPostingArchive(): void
    {
        $upload = tempnam(sys_get_temp_dir(), 'era-upload-');
        self::assertIsString($upload);
        $original = $upload . '.edi';
        $history = $upload . '.history';
        try {
            file_put_contents($upload, 'new remittance');
            file_put_contents($history, 'prior remittance');
            self::assertNull(ManualEraUpload::archiveParsed($upload, '', 1, $original, $history));
            self::assertFileDoesNotExist($original);
            self::assertSame('prior remittance', file_get_contents($history));
            rename($history, $original);
            self::assertNull(ManualEraUpload::archiveParsed($upload, '', 1, $original, $history));
            self::assertFileDoesNotExist($history);
            self::assertSame('prior remittance', file_get_contents($original));
        } finally {
            foreach ([$original, $history, $upload] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testArchivingAcceptsIdenticalRetriesAndPreservesAnExistingOriginal(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'era-upload-');
        self::assertIsString($source);
        $destination = $source . '.edi';
        try {
            file_put_contents($source, 'reviewed remittance');
            $digest = hash_file('sha256', $source);
            self::assertIsString($digest);
            self::assertTrue(ManualEraUpload::archiveReviewedCopy($source, $destination, $digest));
            self::assertTrue(ManualEraUpload::archiveReviewedCopy($source, $destination, $digest));
            file_put_contents($source, 'different remittance');
            $otherDigest = hash_file('sha256', $source);
            self::assertIsString($otherDigest);
            self::assertFalse(ManualEraUpload::archiveReviewedCopy($source, $destination, $otherDigest));
            self::assertSame('reviewed remittance', file_get_contents($destination));
        } finally {
            unlink($source);
            if (is_file($destination)) {
                unlink($destination);
            }
        }
    }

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
}
