<?php

/**
 * A C-CDA zip bundle holds the document and every stylesheet file it needs to render.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use DOMDocument;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Services\CDADocumentService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use XSLTProcessor;
use ZipArchive;

final class CDADocumentServiceTest extends TestCase
{
    private const DOCUMENT = '<ClinicalDocument xmlns="urn:hl7-org:v3"><title>Visit summary</title></ClinicalDocument>';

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
    public function theBundledStylesheetRendersTheDocument(): void
    {
        $path = $this->directory->path . '/bundle.zip';
        (new Filesystem())->dumpFile($path, (new CDADocumentService())->generateCCDAZipBundle(self::DOCUMENT));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->extractTo($this->directory->path));
        $zip->close();

        self::assertFileExists($this->directory->path . '/_narrative-block-attrs.xsl');
        $stylesheet = new DOMDocument();
        self::assertTrue($stylesheet->load($this->directory->path . '/CDA.xsl'));
        $processor = new XSLTProcessor();
        self::assertTrue($processor->importStylesheet($stylesheet));
        $document = new DOMDocument();
        self::assertTrue($document->loadXML(self::DOCUMENT));
        self::assertStringContainsString('Visit summary', (string) $processor->transformToXml($document));
    }
}
