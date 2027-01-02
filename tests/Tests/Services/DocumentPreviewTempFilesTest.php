<?php

/**
 * Making the JPEG preview of an encrypted document leaves no temporary files behind.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Documents\DocumentController;
use OpenEMR\Services\ImageUtilities\HandleImageService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

final class DocumentPreviewTempFilesTest extends TestCase
{
    /** Arbitrary patient id the fixture document belongs to. */
    private const PATIENT_ID = 987657;

    private Filesystem $filesystem;
    private string $tempDir;
    private int $documentId = 0;
    private string $documentFile = '';
    private mixed $previousUserId = null;

    /** @var array<string, mixed> */
    private array $previousGlobals = [];

    protected function setUp(): void
    {
        // A legacy controller, which isn't autoloaded.
        require_once __DIR__ . '/../../../controllers/C_Document.class.php';

        $this->filesystem = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/document-preview-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->tempDir);

        $globals = OEGlobalsBag::getInstance();
        $settings = [
            'document_storage_method' => Document::STORAGE_METHOD_FILESYSTEM,
            'drive_encryption' => true,
            'temporary_files_dir' => $this->tempDir,
        ];
        foreach ($settings as $key => $value) {
            $this->previousGlobals[$key] = $globals->get($key);
            $globals->set($key, $value);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->previousUserId = $session->get('authUserID');
        $session->set('authUserID', 1);

        $content = 'document-preview-test';
        $document = new Document();
        $error = $document->createDocument((string) self::PATIENT_ID, 0, 'scan.pdf', 'application/pdf', $content, '', 1, 1);
        self::assertEmpty($error);
        self::assertTrue($document->is_encrypted());
        $id = $document->get_id();
        self::assertIsNumeric($id);
        $this->documentId = (int) $id;
        $url = $document->get_url();
        self::assertIsString($url);
        $this->documentFile = substr($url, strlen('file://'));
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$this->documentId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$this->documentId]);
        if ($this->documentFile !== '') {
            $this->filesystem->remove([$this->documentFile, $this->previewFile()]);
        }
        $this->filesystem->remove($this->tempDir);
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUserID', $this->previousUserId);
        foreach ($this->previousGlobals as $key => $value) {
            OEGlobalsBag::getInstance()->set($key, $value);
        }
    }

    public function testAFailedConversionLeavesNoTemporaryFiles(): void
    {
        self::assertSame('', $this->preview(null));
        self::assertSame(0, $this->temporaryFilesLeft());
        self::assertFileDoesNotExist($this->previewFile());
    }

    public function testASuccessfulConversionLeavesNoTemporaryFiles(): void
    {
        self::assertSame('jpeg', $this->preview('jpeg'));
        self::assertSame(0, $this->temporaryFilesLeft());
    }

    /** @param ?string $jpeg what the converter writes, or null when it fails */
    private function preview(?string $jpeg): mixed
    {
        $converter = new class ($jpeg, $this->filesystem) extends HandleImageService {
            public function __construct(private readonly ?string $jpeg, private readonly Filesystem $filesystem)
            {
            }

            public function generateDocumentThumbnail(string $sourcePath, string $destinationPath): bool
            {
                if ($this->jpeg === null) {
                    return false;
                }
                $this->filesystem->dumpFile($destinationPath, $this->jpeg);

                return true;
            }
        };
        $controller = new DocumentController(withCsrfToken: false, imageService: $converter);
        $controller->onReturnRetrieveKey();

        return $controller->retrieve_action((string) self::PATIENT_ID, $this->documentId, true, false, true);
    }

    private function previewFile(): string
    {
        return Path::join(Path::getDirectory($this->documentFile), Path::getFilenameWithoutExtension($this->documentFile) . '_converted.jpg');
    }

    private function temporaryFilesLeft(): int
    {
        return (new Finder())->files()->ignoreDotFiles(false)->in($this->tempDir)->count();
    }
}
