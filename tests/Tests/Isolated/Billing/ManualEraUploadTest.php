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
}
