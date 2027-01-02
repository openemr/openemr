<?php

/**
 * The C-CDA upload tells the page when a file could not be stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Events\PatientDocuments\PatientDocumentStoreOffsite;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CarecoordinationUploadTest extends TestCase
{
    /** An older CCD, which the upload stores and lists without staging it. */
    private const C32 = '<ClinicalDocument xmlns="urn:hl7-org:v3"><templateId root="2.16.840.1.113883.3.88.11.32.1"/></ClinicalDocument>';
    private const SESSION_VALUES = ['authUser' => 'admin', 'authUserID' => 1, 'authProvider' => 'Default'];

    /** @var array<string, mixed> */
    private array $savedSession = [];

    private mixed $savedStorageMethod = null;

    protected function setUp(): void
    {
        // These tests are about the files on disk, whatever the site uses.
        $globals = OEGlobalsBag::getInstance();
        $this->savedStorageMethod = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
        }
        foreach (self::SESSION_VALUES as $key => $value) {
            $session->set($key, $value);
        }
        CsrfUtils::setupCsrfKey($session);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('document_storage_method', $this->savedStorageMethod);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    #[Test]
    public function acceptsAStoredFile(): void
    {
        self::assertSame(['status' => 200, 'stored' => 1], $this->upload());
    }

    #[Test]
    public function reportsAFileThatIsNotXml(): void
    {
        self::assertSame(['status' => 500, 'stored' => 0], $this->upload('text/plain'));
    }

    #[Test]
    public function reportsAFileThatCannotBeStored(): void
    {
        self::assertSame(['status' => 500, 'stored' => 0], $this->withoutStorage(fn(): array => $this->upload()));
    }

    #[Test]
    public function acceptsAFileThatWentToRemoteStorage(): void
    {
        self::assertSame(['status' => 200, 'stored' => 0], $this->withRemoteStorage(fn(): array => $this->upload()));
    }

    #[Test]
    public function acceptsAStoredZip(): void
    {
        self::assertSame(['status' => 200, 'stored' => 2], $this->upload(zip: true));
    }

    #[Test]
    public function reportsAZipThatCannotBeStored(): void
    {
        self::assertSame(['status' => 500, 'stored' => 0], $this->withoutStorage(fn(): array => $this->upload(zip: true)));
    }

    #[Test]
    public function acceptsAZipThatWentToRemoteStorage(): void
    {
        self::assertSame(['status' => 200, 'stored' => 0], $this->withRemoteStorage(fn(): array => $this->upload(zip: true)));
    }

    /**
     * @param \Closure(): array{status: int, stored: int} $upload
     * @return array{status: int, stored: int}
     */
    private function withoutStorage(\Closure $upload): array
    {
        $globals = OEGlobalsBag::getInstance();
        $saved = $globals->get('oer_config');
        self::assertIsArray($saved);
        // Nothing can be created below a path that is not a directory. PHP also warns about that.
        $globals->set('oer_config', array_replace_recursive($saved, ['documents' => ['repository' => '/dev/null/']]));
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return $upload();
        } finally {
            restore_error_handler();
            $globals->set('oer_config', $saved);
        }
    }

    /**
     * @param \Closure(): array{status: int, stored: int} $upload
     * @return array{status: int, stored: int}
     */
    private function withRemoteStorage(\Closure $upload): array
    {
        $globals = OEGlobalsBag::getInstance();
        $dispatcher = $globals->getKernel()->getEventDispatcher();
        $listener = static function () use ($globals): void {
            $globals->set('documentStoredRemotely', 'remote-id');
        };
        $dispatcher->addListener(PatientDocumentStoreOffsite::REMOTE_STORAGE_LOCATION, $listener);
        try {
            return $upload();
        } finally {
            $dispatcher->removeListener(PatientDocumentStoreOffsite::REMOTE_STORAGE_LOCATION, $listener);
            $globals->remove('documentStoredRemotely');
        }
    }

    /**
     * Uploads one file, or a ZIP of two, to the import page, then removes what it stored.
     *
     * @return array{status: int, stored: int} the response's HTTP status, and how many documents were stored
     */
    private function upload(string $type = 'text/xml', bool $zip = false): array
    {
        $filesystem = new Filesystem();
        $file = $filesystem->tempnam(sys_get_temp_dir(), 'ccda');
        if ($zip) {
            $archive = new \ZipArchive();
            self::assertTrue($archive->open($file, \ZipArchive::OVERWRITE));
            $archive->addFromString('import/patient1/ccda.xml', self::C32);
            $archive->addFromString('import/patient2/ccda.xml', self::C32);
            $archive->close();
        } else {
            $filesystem->dumpFile($file, self::C32);
        }
        $savedFiles = $_FILES;
        $_FILES = ['file' => ['name' => basename($file) . '.xml', 'type' => $type, 'tmp_name' => $file, 'size' => strlen(self::C32), 'error' => 0]];
        // PHP does not count a file made by a test as uploaded, so the real check never finds a ZIP here.
        $documentsController = new class (new DocumentsTable(), $zip) extends DocumentsController {
            public function __construct(DocumentsTable $table, private readonly bool $zip)
            {
                parent::__construct($table);
            }

            /** @param mixed $request */
            public function isZipUpload($request = null): bool
            {
                return $this->zip;
            }
        };
        $controller = new CarecoordinationController(new CarecoordinationTable(), $documentsController);
        $controller->getRequest()->setMethod('POST');
        $controller->getRequest()->setPost(new Parameters([
            'csrf_token_form' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
            'upload' => '1',
            'patient_id' => '00',
            'document_category' => QueryUtils::fetchSingleValue("SELECT id FROM categories WHERE name = 'CCDA'", 'id'),
        ]));
        try {
            $controller->uploadAction();
        } finally {
            $_FILES = $savedFiles;
            $filesystem->remove($file);
            $ids = $documentsController->uploadStore->storedIds();
            foreach ($ids as $id) {
                $filesystem->remove(substr((new Document($id))->get_url() ?? '', strlen('file://')));
                QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
                QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$id]);
            }
        }
        return ['status' => $controller->getResponse()->getStatusCode(), 'stored' => count($ids)];
    }
}
