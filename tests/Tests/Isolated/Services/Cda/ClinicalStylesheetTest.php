<?php

/**
 * The stylesheets that show a CCD or CCR must not run or fetch what the document names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cda;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ClinicalStylesheetTest extends TestCase
{
    private const STYLESHEETS = __DIR__ . '/../../../../../interface/modules/zend_modules/public/xsl/';

    #[Test]
    public function ccrTextIsEscaped(): void
    {
        $html = $this->transform('ccr.xsl', '<ContinuityOfCareRecord xmlns="urn:astm-org:CCR"><Body><SocialHistory>'
            . '<SocialHistoryElement><Description><Text>&lt;script&gt;x&lt;/script&gt;</Text></Description></SocialHistoryElement>'
            . '</SocialHistory></Body></ContinuityOfCareRecord>');

        $this->assertStringContainsString('&lt;script&gt;x', $html);
        $this->assertStringNotContainsString('<script>x', $html);
    }

    #[Test]
    #[DataProvider('referenceProvider')]
    public function ccrReferenceLinksOnlyToAWebAddress(string $address, bool $isLinked): void
    {
        $html = $this->transform('ccr.xsl', '<ContinuityOfCareRecord xmlns="urn:astm-org:CCR"><References><Reference>'
            . '<Locations><Location><Description><Text>' . $address . '</Text></Description></Location></Locations>'
            . '</Reference></References></ContinuityOfCareRecord>');

        $this->assertStringContainsString($address . '</a>', $html);
        $this->assertSame($isLinked, str_contains($html, 'href="' . $address . '"'));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function referenceProvider(): array
    {
        return [
            'https' => ['https://example.org/a', true],
            'http in capitals' => ['HTTP://example.org/a', true],
            'script' => ['javascript:x()', false],
            'data' => ['data:text/html,x', false],
        ];
    }

    #[Test]
    #[DataProvider('imageProvider')]
    public function ccdImageStaysOnThisHost(string $address, bool $isShown): void
    {
        $html = $this->transform('ccd.xsl', '<ClinicalDocument xmlns="urn:hl7-org:v3"><component><structuredBody><component><section>'
            . '<title>Images</title><text><renderMultiMedia referencedObject="IMG"/></text>'
            . '<entry><observationMedia ID="IMG"><value mediaType="image/gif"><reference value="' . $address . '"/></value></observationMedia></entry>'
            . '</section></component></structuredBody></component></ClinicalDocument>');

        $this->assertStringContainsString('<img', $html);
        $this->assertSame($isShown, str_contains($html, 'src='));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function imageProvider(): array
    {
        return [
            'local file' => ['scan.gif', true],
            'embedded' => ['data:image/gif;base64,R0lGODlhAQABAAAAACw=', true],
            'other host' => ['https://example.org/a.gif', false],
            'other host without a scheme' => ['//example.org/a.gif', false],
            'other host with backslashes' => ['\\\\example.org/a.gif', false],
            'other host behind white space' => ['/&#9;/example.org/a.gif', false],
        ];
    }

    /** Runs a document through a stylesheet, as the document viewer does. */
    private function transform(string $stylesheet, string $xml): string
    {
        $source = new \DOMDocument();
        $this->assertTrue($source->loadXML($xml));
        $style = new \DOMDocument();
        $this->assertTrue($style->load(self::STYLESHEETS . $stylesheet));
        $processor = new \XSLTProcessor();
        $this->assertTrue($processor->importStylesheet($style));
        $html = $processor->transformToXml($source);
        $this->assertIsString($html);
        return $html;
    }
}
