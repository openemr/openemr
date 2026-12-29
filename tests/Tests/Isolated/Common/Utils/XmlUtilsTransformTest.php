<?php

/**
 * Tests for applying a stylesheet with XmlUtils
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Common\Utils\XmlParseException;
use OpenEMR\Common\Utils\XmlUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class XmlUtilsTransformTest extends TestCase
{
    private const STYLESHEET = <<<'XML'
        <xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
            <xsl:output method="html" encoding="UTF-8"/>
            <xsl:template match="/patient"><p><xsl:value-of select="name"/></p></xsl:template>
            <xsl:template match="/nothing"/>
        </xsl:stylesheet>
        XML;

    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create('openemr_test_');
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    #[Test]
    public function returnsTheTransformedDocument(): void
    {
        $html = XmlUtils::transform('<patient><name>Ana &amp; José</name></patient>', $this->stylesheet(self::STYLESHEET));

        self::assertSame('<p>Ana &amp; José</p>', trim($html));
    }

    #[Test]
    public function returnsAnEmptyStringWhenTheStylesheetWritesNothing(): void
    {
        self::assertSame('', trim(XmlUtils::transform('<nothing/>', $this->stylesheet(self::STYLESHEET))));
    }

    #[Test]
    public function rejectsXmlThatCannotBeParsed(): void
    {
        $this->expectException(XmlParseException::class);
        XmlUtils::transform('<patient>', $this->stylesheet(self::STYLESHEET));
    }

    #[Test]
    public function rejectsAStylesheetThatCannotBeLoaded(): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Failed to load the XSLT stylesheet');
            XmlUtils::transform('<patient/>', $this->stylesheet('<xsl:stylesheet'));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function stylesheet(string $xsl): string
    {
        $path = $this->directory->path . '/test.xsl';
        (new Filesystem())->dumpFile($path, $xsl);

        return $path;
    }
}
