<?php

/**
 * Test manual ERA parsing and archive identity.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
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

    public function testFilteredGetterOutputCanBeSetAndAppended(): void
    {
        $event = new ManualEraArchivedEvent('sample', str_repeat('a', 64), 2, [['1', '2'], ['3', '4']]);
        $event->setInvoiceMatches($event->getInvoiceMatches());
        self::assertSame([['1', '2'], ['3', '4']], $event->getInvoiceMatches());
        $matches = array_slice($event->getInvoiceMatches(), 1);
        $event->setInvoiceMatches($matches);
        $event->addInvoiceMatches($event->getInvoiceMatches());
        self::assertSame([['3', '4'], ['3', '4']], $event->getInvoiceMatches());
    }

    public function testPayerFormattedPairsRoundTripWithoutAllowingNewInvalidIds(): void
    {
        $event = new ManualEraArchivedEvent('sample', str_repeat('a', 64), 1, [['1', '2A']]);
        $matches = $event->getInvoiceMatches();
        $event->setInvoiceMatches([]);
        $event->addInvoiceMatches($matches);
        self::assertSame($matches, $event->getInvoiceMatches());
        $this->expectException(\InvalidArgumentException::class);
        $event->setInvoiceMatches([['3', '2A']]);
    }

    public function testInvalidIdsDoNotPartiallyReplaceMatches(): void
    {
        $event = new ManualEraArchivedEvent('sample', str_repeat('a', 64), 1, [['1', '2']]);
        foreach ([false, null, 1.5, -1, '00', '1e2', ' 2', '2x'] as $invalid) {
            try {
                $event->setInvoiceMatches([[3, '4'], ['5', $invalid]]);
                self::fail('Invalid ID accepted');
            } catch (\InvalidArgumentException) {
                self::assertSame([['1', '2']], $event->getInvoiceMatches());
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
