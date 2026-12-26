<?php

/**
 * Envelope documents stay on the stock PDF when the site template has
 * not opted in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Billing\Statement\StatementEnvelopeDocuments;
use OpenEMR\Billing\StatementEnvelope;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Pdf\ConfigMpdf;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class StatementEnvelopeDocumentsTest extends TestCase
{
    public function testStockPdfWhenTheSiteTemplateIsAbsent(): void
    {
        $this->assertFalse(StatementEnvelopeDocuments::siteSupportsWindows());
        $this->assertFalse(StatementEnvelopeDocuments::textMarginsAreZero());
        $this->assertNull(StatementEnvelopeDocuments::refusalMessage());
        $this->assertSame('<p>Later sheet</p>', StatementEnvelopeDocuments::forOnePatient('<p>Later sheet</p>'));
        $this->assertSame(ConfigMpdf::getConfigMpdf(), StatementEnvelopeDocuments::pdfConfig());
    }

    #[RunInSeparateProcess]
    public function testWindowedPdfUsesZeroMargins(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $bag = OEGlobalsBag::getInstance();
        $bag->set('statement_envelope', 'hash9');
        $bag->set('pdf_size', 'LETTER');

        $this->assertTrue(StatementEnvelopeDocuments::siteSupportsWindows());
        $cfg = StatementEnvelopeDocuments::pdfConfig();
        $this->assertSame(0, $cfg['margin_left']);
        $this->assertSame(0, $cfg['margin_top']);
        $this->assertTrue(StatementEnvelopeDocuments::textMarginsAreZero());
        $html = '<div class="stmt-env-sheet" style="page-break-before:always;">later</div>';
        $one = StatementEnvelopeDocuments::forOnePatient($html);
        $this->assertStringNotContainsString('page-break-before:always', $one);
        $this->assertStringContainsString('<style>', $one);
    }

    #[RunInSeparateProcess]
    public function testUnsupportedPaperIsRefused(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9, [], 'A99');
        $message = StatementEnvelopeDocuments::refusalMessage(StatementDelivery::Pdf, $env, '0');
        $this->assertNotNull($message);
        $this->assertStringContainsString('paper size', $message);
        $this->assertStringContainsString('PDF', $message);
    }

    #[RunInSeparateProcess]
    public function testHash10OnAShortSheetIsRefused(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH10, [], 'A5');
        $message = StatementEnvelopeDocuments::refusalMessage(null, $env, '1');
        $this->assertNotNull($message);
        $this->assertStringContainsString('#10', $message);
    }

    #[RunInSeparateProcess]
    public function testATextWindowThatCannotHoldAnAddressIsRefused(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '4',
            'return_height' => '1',
            'return_width' => '3.5',
            'return_left' => '0.5',
            'return_bottom' => '2',
            'to_height' => '0.5',
            'to_width' => '3.5',
            'to_left' => '0.5',
            'to_bottom' => '0.5',
        ], 'LETTER');
        $message = StatementEnvelopeDocuments::refusalMessage(StatementDelivery::Download, $env, '0');
        $this->assertNotNull($message);
        $this->assertStringContainsString('window', $message);
        $this->assertStringContainsString('downloaded', $message);
    }
}
