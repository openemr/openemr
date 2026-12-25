<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\ManualEraUpload;
use OpenEMR\Events\Billing\ManualEraArchivedEvent;
use PHPUnit\Framework\TestCase;

final class ManualEraUploadTest extends TestCase
{
    public function testListenersSeeNativeMatchesAndEarlierChanges(): void
    {
        $event = new ManualEraArchivedEvent('sample', str_repeat('a', 64), 2, [['1', '2']]);
        $event->addInvoiceMatches([[3, 4]]);
        self::assertSame([['1', '2'], ['3', '4']], $event->getInvoiceMatches());
        $event->setInvoiceMatches([[5, 6]]);
        self::assertSame([['5', '6']], $event->getInvoiceMatches());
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
