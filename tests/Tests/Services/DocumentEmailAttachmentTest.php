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
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DocumentEmailAttachmentTest extends TestCase
{
    private const FIXTURE_PID = 987655;

    private const PLAINTEXT = "phase2-email-attachment-plaintext-unique\n";

    /** @var list<Document> */
    private array $createdDocuments = [];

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

        $globals = OEGlobalsBag::getInstance();
        $this->hadStorageMethod = $globals->has('document_storage_method');
        $this->previousStorageMethod = $this->hadStorageMethod
            ? $globals->getInt('document_storage_method')
            : null;
        $this->hadDriveEncryption = $globals->has('drive_encryption');
        $this->previousDriveEncryption = $this->hadDriveEncryption
            ? $globals->getBoolean('drive_encryption')
            : null;
        $this->previousCouchGlobals = [];
        foreach (self::COUCH_GLOBAL_KEYS as $key) {
            if ($globals->has($key)) {
                $this->previousCouchGlobals[$key] = $globals->get($key);
            }
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->createdDocuments as $document) {
                $this->deleteFixtureStorage($document);
                $documentId = $document->get_id();
                if (!is_numeric($documentId)) {
                    continue;
                }
                $id = (int) $documentId;
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM categories_to_documents WHERE document_id = ?',
                    [$id]
                );
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM documents WHERE id = ?',
                    [$id]
                );
            }
            $this->createdDocuments = [];
        } finally {
            $this->restoreGlobalsConfiguration();
            ServiceContainer::reset();
        }
    }

    private function restoreGlobalsConfiguration(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadStorageMethod) {
            $globals->set('document_storage_method', $this->previousStorageMethod);
        } else {
            $globals->remove('document_storage_method');
        }
        if ($this->hadDriveEncryption) {
            $globals->set('drive_encryption', $this->previousDriveEncryption);
        } else {
            $globals->remove('drive_encryption');
        }
        foreach (self::COUCH_GLOBAL_KEYS as $key) {
            if (array_key_exists($key, $this->previousCouchGlobals)) {
                $globals->set($key, $this->previousCouchGlobals[$key]);
            } else {
                $globals->remove($key);
            }
        }
    }

    private function deleteFixtureStorage(Document $document): void
    {
        $couchDocId = $document->get_couch_docid();
        $couchRevId = $document->get_couch_revid();
        if (is_string($couchDocId) && $couchDocId !== '' && is_string($couchRevId) && $couchRevId !== '') {
            (new CouchDB())->DeleteDoc($couchDocId, $couchRevId);
            return;
        }

        $path = $this->filesystemPathForDocument($document);
        if ($path !== null && is_file($path)) {
            unlink($path);
        }
    }

    private function filesystemPathForDocument(Document $document): ?string
    {
        $urlRaw = $document->get_url();
        if (!is_string($urlRaw) || $urlRaw === '') {
            return null;
        }
        $url = preg_replace('|^(.*)://|', '', $urlRaw);
        $fromAll = explode('/', (string) $url);
        $fromFilename = array_pop($fromAll);
        $fromPathnameArray = [];
        for ($i = 0; $i < $document->get_path_depth(); $i++) {
            $fromPathnameArray[] = array_pop($fromAll);
        }
        $fromPathnameArray = array_reverse($fromPathnameArray);
        $fromPathname = implode('/', $fromPathnameArray);
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '' || $fromFilename === '') {
            return null;
        }
        return $siteDir . '/documents/' . $fromPathname . '/' . $fromFilename;
    }

    /**
     * easy stack exposes CouchDB as host "couchdb"; a site installed under
     * easy-light may still have localhost / empty credentials in globals.
     */
    private function configureCouchdbFromComposeEnv(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set(
            'couchdb_host',
            $this->couchSetting('OPENEMR_SETTING_couchdb_host', 'couchdb_host', 'couchdb')
        );
        $globals->set(
            'couchdb_port',
            $this->couchSetting('OPENEMR_SETTING_couchdb_port', 'couchdb_port', '6984')
        );
        $globals->set(
            'couchdb_user',
            $this->couchSetting('OPENEMR_SETTING_couchdb_user', 'couchdb_user', 'admin')
        );
        $globals->set(
            'couchdb_pass',
            $this->couchSetting('OPENEMR_SETTING_couchdb_pass', 'couchdb_pass', 'password')
        );
        $globals->set(
            'couchdb_dbase',
            $this->couchSetting('OPENEMR_SETTING_couchdb_dbase', 'couchdb_dbase', 'example')
        );

        // Honor env override; otherwise preserve an existing site setting; else
        // default to HTTPS for the easy compose stack.
        $sslEnv = getenv('OPENEMR_SETTING_couchdb_connection_ssl');
        if ($sslEnv !== false && $sslEnv !== '') {
            $globals->set('couchdb_connection_ssl', filter_var($sslEnv, FILTER_VALIDATE_BOOLEAN));
        } elseif (!$globals->has('couchdb_connection_ssl')) {
            $globals->set('couchdb_connection_ssl', true);
        }

        $selfSignedEnv = getenv('OPENEMR_SETTING_couchdb_ssl_allow_selfsigned');
        if ($selfSignedEnv !== false && $selfSignedEnv !== '') {
            $globals->set('couchdb_ssl_allow_selfsigned', filter_var($selfSignedEnv, FILTER_VALIDATE_BOOLEAN));
        } elseif (!$globals->has('couchdb_ssl_allow_selfsigned')) {
            $globals->set('couchdb_ssl_allow_selfsigned', true);
        }
    }

    /**
     * Env override, else existing global, else easy-stack default.
     */
    private function couchSetting(string $envKey, string $globalKey, string $default): string
    {
        $env = getenv($envKey);
        if ($env !== false && $env !== '') {
            return $env;
        }
        $globals = OEGlobalsBag::getInstance();
        if ($globals->has($globalKey)) {
            $current = $globals->getString($globalKey);
            if ($current !== '') {
                return $current;
            }
        }
        return $default;
    }

    /**
     * Ensure CouchDB is reachable and the configured database exists (PUT).
     * Skip when the service is not part of this stack (e.g. easy-light).
     */
    private function ensureCouchdbReadyOrSkip(): void
    {
        $this->configureCouchdbFromComposeEnv();
        try {
            $couch = new CouchDB();
            $reachable = $couch->check_connection();
        } catch (\Throwable $e) {
            // DNS / TLS / warning-to-exception failures (common on CI stacks without CouchDB).
            self::markTestSkipped(
                'CouchDB is not reachable: ' . $e->getMessage()
            );
        }
        if (!$reachable) {
            self::markTestSkipped(
                'CouchDB is not reachable (configure OPENEMR_SETTING_couchdb_* or use the easy compose stack).'
            );
        }
        try {
            // createDB() always returns true and discards the response; probe a
            // write so a rejected/missing database skips instead of failing later.
            $couch->createDB();
            $probeId = 'phpunit-couch-probe-' . uniqid('', true);
            $probe = $couch->save_doc(['_id' => $probeId, 'data' => 'probe']);
            if (!is_object($probe) || empty($probe->id) || empty($probe->rev)) {
                self::markTestSkipped('CouchDB database is not usable for writes');
            }
            $couch->DeleteDoc((string) $probe->id, (string) $probe->rev);
        } catch (\Throwable $e) {
            self::markTestSkipped(
                'CouchDB database could not be prepared: ' . $e->getMessage()
            );
        }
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

    #[IgnoreDeprecations]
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
        $globals = OEGlobalsBag::getInstance();
        $globals->set('document_storage_method', $storageMethod);
        $globals->set('drive_encryption', $driveEncryption);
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
        $this->createdDocuments[] = $document;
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

        $path = $this->filesystemPathForDocument($document);
        self::assertNotNull($path);
        self::assertFileExists($path);
        return file_get_contents($path);
    }
}
