<?php

/**
 * A C-CDA download holds only the files that its own request made.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\EncountermanagerController;
use Carecoordination\Model\EncountermanagerTable;
use Laminas\Router\RouteMatch;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use ZipArchive;

final class EncountermanagerDownloadTest extends TestCase
{
    private const DOCUMENT = '<ClinicalDocument xmlns="urn:hl7-org:v3"><title>Visit summary</title></ClinicalDocument>';

    /** @var list<string> */
    private array $otherDirectories = [];

    private mixed $savedUser = null;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedUser = $session->get('authUser');
        $session->set('authUser', 'admin');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->otherDirectories);
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->savedUser);
    }

    #[Test]
    public function downloadHoldsOnlyItsOwnFiles(): void
    {
        // Stand in for a download that another request started at the same moment.
        $now = time();
        foreach (range($now, $now + 5) as $second) {
            $path = sys_get_temp_dir() . '/CCDA_Patient_Documents_' . $second;
            $this->otherDirectories[] = $path;
            (new Filesystem())->dumpFile($path . '/other-request.xml', self::DOCUMENT);
        }

        self::assertNotContains('other-request.xml', $this->filesInDownload());
        foreach ($this->otherDirectories as $path) {
            self::assertFileExists($path . '/other-request.xml');
        }
    }

    #[Test]
    public function downloadHoldsTheStylesheet(): void
    {
        self::assertSame(['CDA.xsl'], $this->filesInDownload());
    }

    #[Test]
    public function downloadKeepsOnlyTheZip(): void
    {
        $this->filesInDownload();

        // The download's own directory stays until PHP shuts down, so this finds it.
        $files = Finder::create()->in(sys_get_temp_dir() . '/ccda_export_*')->notName('*.zip');
        self::assertCount(0, $files);
    }

    #[Test]
    public function renderingADocumentLeavesNoFile(): void
    {
        $before = $this->renderedFiles();
        $html = (new EncountermanagerTable())->getCcdaAsHTML(self::DOCUMENT);

        self::assertStringContainsString('Visit summary', $html);
        self::assertSame($before, $this->renderedFiles());
    }

    /**
     * @return list<string>
     */
    private function filesInDownload(): array
    {
        $table = self::createStub(EncountermanagerTable::class);
        $table->method('getFileID')->willReturn([]);
        $controller = new EncountermanagerController($table);
        $controller->getEvent()->setRouteMatch(new RouteMatch(['pids' => '1', 'document_type' => 'ccd']));

        ob_start();
        try {
            $controller->downloadallAction();
        } finally {
            $body = (string) ob_get_clean();
        }

        $directory = TemporaryDirectory::create('openemr_test_');
        $path = $directory->path . '/download.zip';
        (new Filesystem())->dumpFile($path, $body);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        $directory->remove();

        return $names;
    }

    /**
     * @return list<string>
     */
    private function renderedFiles(): array
    {
        $files = Finder::create()->files()->in(sys_get_temp_dir())->depth(0)->name('out_*.html')->sortByName();

        return array_keys(iterator_to_array($files));
    }
}
