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
    public function testRetryCompletesMissingCopyAndKeepsExistingOriginal(): void
    {
        $dir = sys_get_temp_dir() . '/manual-era-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            $upload = $dir . '/upload';
            $original = $dir . '/original.edi';
            $history = $dir . '/history.835';
            file_put_contents($upload, 'original bytes');
            $digest = hash_file('sha256', $upload);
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
