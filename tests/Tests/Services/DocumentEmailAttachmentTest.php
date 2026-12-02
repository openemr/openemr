<?php

/**
 * Phase 2: document email attachment must be Document::get_data() plaintext
 * passed to PHPMailer::addStringAttachment (no temp file on disk).
 *
 * With drive_encryption on, the pre-fix note_action path attached on-disk /
 * CouchDB ciphertext (CouchDB also base64-decoded that ciphertext). This suite
 * documents that bug and asserts resolveEmailAttachment returns plaintext.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use C_Document;
use CouchDB;
use Document;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DocumentEmailAttachmentTest extends TestCase
{
    private const FIXTURE_PID = 987655;

    private const PLAINTEXT = "phase2-email-attachment-plaintext-unique\n";

    /** @var list<int> */
    private array $createdDocumentIds = [];

    private mixed $previousStorageMethod;

    private mixed $previousDriveEncryption;

    /** @var array<string, mixed> */
    private array $previousCouchGlobals = [];

    private bool $hadStorageMethod = false;

    private bool $hadDriveEncryption = false;

    private const COUCH_GLOBAL_KEYS = [
        'couchdb_host',
        'couchdb_port',
        'couchdb_user',
        'couchdb_pass',
        'couchdb_dbase',
        'couchdb_connection_ssl',
        'couchdb_ssl_allow_selfsigned',
    ];

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../../controllers/C_Document.class.php';

        $this->hadStorageMethod = array_key_exists('document_storage_method', $GLOBALS);
        $this->previousStorageMethod = $GLOBALS['document_storage_method'] ?? null;
        $this->hadDriveEncryption = array_key_exists('drive_encryption', $GLOBALS);
        $this->previousDriveEncryption = $GLOBALS['drive_encryption'] ?? null;
        $this->previousCouchGlobals = [];
        foreach (self::COUCH_GLOBAL_KEYS as $key) {
            if (array_key_exists($key, $GLOBALS)) {
                $this->previousCouchGlobals[$key] = $GLOBALS[$key];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->createdDocumentIds as $documentId) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM categories_to_documents WHERE document_id = ?',
                [$documentId]
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM documents WHERE id = ?',
                [$documentId]
            );
        }
        $this->createdDocumentIds = [];

        if ($this->hadStorageMethod) {
            $GLOBALS['document_storage_method'] = $this->previousStorageMethod;
        } else {
            unset($GLOBALS['document_storage_method']);
        }
        if ($this->hadDriveEncryption) {
            $GLOBALS['drive_encryption'] = $this->previousDriveEncryption;
        } else {
            unset($GLOBALS['drive_encryption']);
        }
        foreach (self::COUCH_GLOBAL_KEYS as $key) {
            if (array_key_exists($key, $this->previousCouchGlobals)) {
                $GLOBALS[$key] = $this->previousCouchGlobals[$key];
            } else {
                unset($GLOBALS[$key]);
            }
        }
        ServiceContainer::reset();
    }

    /**
     * easy stack exposes CouchDB as host "couchdb"; a site installed under
     * easy-light may still have localhost / empty credentials in globals.
     */
    private function configureCouchdbFromComposeEnv(): void
    {
        $GLOBALS['couchdb_host'] = getenv('OPENEMR_SETTING_couchdb_host') ?: 'couchdb';
        $GLOBALS['couchdb_port'] = getenv('OPENEMR_SETTING_couchdb_port') ?: '6984';
        $GLOBALS['couchdb_user'] = getenv('OPENEMR_SETTING_couchdb_user') ?: 'admin';
        $GLOBALS['couchdb_pass'] = getenv('OPENEMR_SETTING_couchdb_pass') ?: 'password';
        $GLOBALS['couchdb_dbase'] = getenv('OPENEMR_SETTING_couchdb_dbase') ?: 'example';
        $GLOBALS['couchdb_connection_ssl'] = true;
        $GLOBALS['couchdb_ssl_allow_selfsigned'] = true;
    }

    /**
     * Ensure CouchDB is reachable and the configured database exists (PUT).
     * Skip when the service is not part of this stack (e.g. easy-light).
     */
    private function ensureCouchdbReadyOrSkip(): void
    {
        $this->configureCouchdbFromComposeEnv();
        $couch = new CouchDB();
        if (!$couch->check_connection()) {
            self::markTestSkipped(
                'CouchDB is not reachable (configure OPENEMR_SETTING_couchdb_* or use the easy compose stack).'
            );
        }
        // createDB() is idempotent enough for tests: success or "already exists".
        $couch->createDB();
    }

    /**
     * @return array<string, array{int, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function storageEncryptionProvider(): array
    {
        return [
            'filesystem encryption off' => [Document::STORAGE_METHOD_FILESYSTEM, false, false],
            'filesystem encryption on' => [Document::STORAGE_METHOD_FILESYSTEM, true, true],
            'couchdb encryption off' => [Document::STORAGE_METHOD_COUCHDB, false, false],
            'couchdb encryption on' => [Document::STORAGE_METHOD_COUCHDB, true, true],
        ];
    }

    #[DataProvider('storageEncryptionProvider')]
    public function testResolvedAttachmentIsPlaintextInMemory(
        int $storageMethod,
        bool $driveEncryption,
        bool $legacyPathDiffersWhenEncrypted,
    ): void {
        if ($storageMethod === Document::STORAGE_METHOD_COUCHDB) {
            $this->ensureCouchdbReadyOrSkip();
        }

        $document = $this->createFixtureDocument($storageMethod, $driveEncryption);
        self::assertSame(self::PLAINTEXT, $document->get_data());

        $legacyBytes = $this->legacyNoteActionAttachmentBytes($document);
        if ($legacyPathDiffersWhenEncrypted) {
            self::assertNotSame(
                self::PLAINTEXT,
                $legacyBytes,
                'Legacy note_action path must NOT attach plaintext when drive_encryption is on'
            );
        } else {
            self::assertSame(
                self::PLAINTEXT,
                $legacyBytes,
                'Legacy note_action path attached plaintext when drive_encryption is off'
            );
        }

        $controller = new C_Document();
        $method = new ReflectionMethod(C_Document::class, 'resolveEmailAttachment');
        $resolved = $method->invoke($controller, $document);
        self::assertIsArray($resolved);
        self::assertSame(self::PLAINTEXT, $resolved['contents']);
        self::assertNotSame('', $resolved['filename']);
        self::assertNotSame('', $resolved['mimetype']);
    }

    private function createFixtureDocument(int $storageMethod, bool $driveEncryption): Document
    {
        $GLOBALS['document_storage_method'] = $storageMethod;
        $GLOBALS['drive_encryption'] = $driveEncryption;
        // CryptoGen caches shouldEncryptForFilesystem at construction.
        ServiceContainer::reset();

        $systemUser = (new UserService())->getSystemUser();
        self::assertIsArray($systemUser);
        $owner = (int) $systemUser['id'];

        $data = self::PLAINTEXT;
        $document = new Document();
        $error = $document->createDocument(
            (string) self::FIXTURE_PID,
            0,
            'phase2-email-' . uniqid('', true) . '.txt',
            'text/plain',
            $data,
            '',
            1,
            $owner
        );
        self::assertSame('', $error, 'createDocument should succeed');
        $rawId = $document->get_id();
        self::assertTrue(is_numeric($rawId));
        $this->createdDocumentIds[] = (int) $rawId;
        self::assertSame($driveEncryption, $document->is_encrypted());
        $storedMethod = $document->get_storagemethod();
        self::assertTrue(is_int($storedMethod) || is_numeric($storedMethod));
        self::assertSame($storageMethod, (int) $storedMethod);

        return $document;
    }

    /**
     * Reproduce the pre-fix note_action attachment bytes (file path or
     * CouchDB base64_decode of the stored blob).
     */
    private function legacyNoteActionAttachmentBytes(Document $document): string|false
    {
        $couchDocId = $document->get_couch_docid();
        $couchRevId = $document->get_couch_revid();
        if ($couchDocId && $couchRevId) {
            $resp = (new CouchDB())->retrieve_doc($couchDocId);
            self::assertIsObject($resp);
            self::assertTrue(property_exists($resp, 'data'));
            $stored = $resp->data;
            self::assertTrue(is_string($stored) || is_numeric($stored));
            return base64_decode((string) $stored);
        }

        $urlRaw = $document->get_url();
        self::assertTrue(is_string($urlRaw) || $urlRaw === null);
        $url = preg_replace('|^(.*)://|', '', (string) $urlRaw);
        $fromAll = explode('/', (string) $url);
        $fromFilename = array_pop($fromAll);
        $fromPathnameArray = [];
        for ($i = 0; $i < $document->get_path_depth(); $i++) {
            $fromPathnameArray[] = array_pop($fromAll);
        }
        $fromPathnameArray = array_reverse($fromPathnameArray);
        $fromPathname = implode('/', $fromPathnameArray);
        $siteDir = OEGlobalsBag::getInstance()->get('OE_SITE_DIR');
        self::assertIsString($siteDir);
        $path = $siteDir . '/documents/' . $fromPathname . '/' . $fromFilename;
        self::assertFileExists($path);
        return file_get_contents($path);
    }
}
