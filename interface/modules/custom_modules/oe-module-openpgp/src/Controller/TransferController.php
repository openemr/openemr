<?php

/**
 * Secure transfer export/import UI (USB download + package upload).
 *
 * Returns 404 when openpgp_transfer_enabled is off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Controller;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\DbKeyRegistry;
use OpenEMR\Modules\OpenPgp\Key\DbVerifiedRecipientResolver;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Transfer\DbTransferAuditRepository;
use OpenEMR\Modules\OpenPgp\Transfer\PasswordFallbackPassphraseFactory;
use OpenEMR\Modules\OpenPgp\Transfer\TransferAuditRecord;
use OpenEMR\Modules\OpenPgp\Transfer\TransferFile;
use OpenEMR\Modules\OpenPgp\Transfer\TransferImportPreview;
use OpenEMR\Modules\OpenPgp\Transfer\TransferImportService;
use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;
use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageReader;
use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;
use ParagonIE\ConstantTime\Base64;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Loader\FilesystemLoader;

final readonly class TransferController
{
    public function __construct(
        private OpenPgpModuleSettings $settings,
        private DbKeyRegistry $keys,
        private TransferPackageBuilder $builder,
        private TransferImportService $importer,
        private PasswordFallbackPassphraseFactory $passwordFallback,
        private DbTransferAuditRepository $audit,
        private DbVerifiedRecipientResolver $recipients,
        private string $moduleRoot,
    ) {
    }

    public static function fromGlobals(): self
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        if ($gpg === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg binary required');
        }
        $crypto = ServiceContainer::getCrypto();
        $keys = new DbKeyRegistry($crypto);
        $cryptor = new GpgPackageCryptor($gpg);
        $moduleRoot = dirname(__DIR__, 2);
        $catalog = PassphraseLanguageCatalog::fromModuleRoot($moduleRoot);
        $passwordFallback = new PasswordFallbackPassphraseFactory($settings, $catalog);
        $builder = new TransferPackageBuilder($cryptor, $settings, $passwordFallback, gpgBinary: $gpg);
        $audit = new DbTransferAuditRepository();
        $importer = new TransferImportService(
            new TransferPackageReader($cryptor),
            $audit,
            $keys,
        );
        return new self(
            $settings,
            $keys,
            $builder,
            $importer,
            $passwordFallback,
            $audit,
            new DbVerifiedRecipientResolver(),
            $moduleRoot,
        );
    }

    public function handle(Request $request): Response
    {
        if (!$this->settings->isTransferEnabled()) {
            return new Response('Not Found', \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
        }
        if (!AclMain::aclCheckCore('patients', 'docs')) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $flash = '';
        $error = '';
        $preview = null;
        $passphraseOnce = null;
        $exportToken = null;
        $download = null;

        if ($request->isMethod('POST')) {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            if (
                $request->request->getString('action') === 'import_confirm'
                && !AclMain::aclCheckCore('patients', 'docs', '', ['write', 'addonly'])
            ) {
                return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
            }
            try {
                $result = $this->handlePost($request);
                $flash = $result['flash'] ?? '';
                $preview = $result['preview'] ?? null;
                $passphraseOnce = $result['passphrase'] ?? null;
                $exportToken = $result['export_token'] ?? null;
                $download = $result['download'] ?? null;
            } catch (OpenPgpCryptoException | SqlQueryException $e) {
                $error = 'OpenPGP transfer operation failed.';
                ServiceContainer::getLogger()->error('OpenPGP transfer action failed', [
                    'exception' => $e,
                ]);
            }
        }

        if (is_array($download)) {
            return new Response($download['bytes'], \Symfony\Component\HttpFoundation\Response::HTTP_OK, [
                'Content-Type' => 'application/pgp-encrypted',
                'Content-Disposition' => 'attachment; filename="' . $download['filename'] . '"',
            ]);
        }

        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath($this->moduleRoot . '/templates', 'openpgp');
        }
        $html = $twig->render('@openpgp/transfer.html.twig', [
            'flash' => $flash,
            'error' => $error,
            'csrf' => CsrfUtils::collectCsrfToken($session),
            'password_fallback_available' => $this->passwordFallback->isAvailable(),
            'preview' => $preview,
            'passphrase_once' => $passphraseOnce,
            'export_token' => is_string($exportToken) ? $exportToken : '',
            'verified_keys' => array_values(array_filter(
                $this->keys->listForAdmin(),
                static fn(array $k): bool => !$k['revoked'] && $k['verified_at'] !== null && !$k['has_secret'],
            )),
        ]);
        return new Response($html);
    }

    /**
     * @return array{flash?: string, preview?: TransferImportPreview, passphrase?: string, export_token?: string, download?: array{filename: string, bytes: string}}
     */
    private function handlePost(Request $request): array
    {
        $action = $request->request->getString('action');
        return match ($action) {
            'export_recipient' => $this->exportRecipient($request),
            'export_password' => $this->exportPassword($request),
            'download_export' => $this->downloadExport($request),
            'import_preview' => $this->importPreview($request),
            'import_confirm' => $this->importConfirm($request),
            default => ['flash' => ''],
        };
    }

    /**
     * @return array{download: array{filename: string, bytes: string}}
     */
    private function downloadExport(Request $request): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $stored = $session->get('openpgp_export_package');
        if (!is_array($stored)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no export package in session');
        }
        $storedToken = is_string($stored['token'] ?? null) ? (string) $stored['token'] : '';
        $postedToken = $request->request->getString('export_token');
        if ($storedToken === '' || $postedToken === '' || !hash_equals($storedToken, $postedToken)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: export download does not match this passphrase page');
        }
        SessionUtil::unsetSession('openpgp_export_package');
        $filename = is_string($stored['filename'] ?? null) ? (string) $stored['filename'] : 'oe-transfer.pgp';
        $b64 = is_string($stored['bytes'] ?? null) ? (string) $stored['bytes'] : '';
        try {
            $bytes = Base64::decode($b64, true);
        } catch (\RangeException) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: empty export package');
        }
        if ($bytes === '') {
            throw new OpenPgpCryptoException('OpenPGP operation failed: empty export package');
        }
        return ['download' => ['filename' => $filename, 'bytes' => $bytes]];
    }

    /**
     * @return array{download: array{filename: string, bytes: string}}
     */
    private function exportRecipient(Request $request): array
    {
        $sender = $this->keys->getSiteKey();
        if ($sender === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: site key missing');
        }
        $files = $this->filesFromUpload($request);
        $email = trim($request->request->getString('recipient_email'));
        $fp = strtoupper(trim($request->request->getString('recipient_fingerprint')));
        $recipient = null;
        if ($email !== '') {
            $recipient = $this->recipients->findVerifiedByEmail($email);
        }
        if ($recipient === null && $fp !== '') {
            $pub = $this->keys->findByFingerprint($fp);
            $verified = false;
            foreach ($this->keys->listForAdmin() as $row) {
                if ($row['fingerprint'] === $fp && $row['verified_at'] !== null && !$row['revoked']) {
                    $verified = true;
                    break;
                }
            }
            if ($pub !== null) {
                $recipient = new TransferRecipient($pub->fingerprint, $pub->armoredPublicKey, $verified);
            }
        }
        if ($recipient === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: recipient key not found');
        }
        $built = $this->builder->buildForRecipient($files, $sender, $recipient);
        $pid = $request->request->getInt('pid');
        $userId = $this->authUserId();
        $this->audit->record(new TransferAuditRecord(
            'export',
            'usb',
            max(0, $pid),
            $recipient->fingerprint,
            $built->packageSha3_512,
            $built->manifestJson,
            $userId,
        ));
        return ['download' => ['filename' => $built->filename, 'bytes' => $built->ciphertext]];
    }

    /**
     * @return array{download?: array{filename: string, bytes: string}, passphrase?: string, export_token?: string, flash?: string}
     */
    private function exportPassword(Request $request): array
    {
        if (!$this->passwordFallback->isAvailable()) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: password fallback unavailable');
        }
        $sender = $this->keys->getSiteKey();
        if ($sender === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: site key missing');
        }
        $files = $this->filesFromUpload($request);
        $built = $this->builder->buildPasswordProtected($files, $sender);
        $pid = $request->request->getInt('pid');
        $userId = $this->authUserId();
        $this->audit->record(new TransferAuditRecord(
            'export',
            'usb',
            max(0, $pid),
            null,
            $built->packageSha3_512,
            $built->manifestJson,
            $userId,
        ));
        // Passphrase is shown once on the next page; package download is bound to this page.
        $exportToken = bin2hex(random_bytes(16));
        SessionUtil::setSession('openpgp_export_package', [
            'filename' => $built->filename,
            'bytes' => base64_encode($built->ciphertext),
            'token' => $exportToken,
        ]);
        return [
            'passphrase' => $built->passphrase ?? '',
            'export_token' => $exportToken,
            'flash' => 'Password package ready. Copy the passphrase now (shown once), then download the file.',
        ];
    }

    /**
     * @return array{preview: TransferImportPreview, flash: string}
     */
    private function importPreview(Request $request): array
    {
        $upload = $request->files->get('package');
        if (!is_object($upload) || !method_exists($upload, 'getPathname')) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: package upload required');
        }
        /** @var \Symfony\Component\HttpFoundation\File\UploadedFile $upload */
        $bytes = file_get_contents($upload->getPathname());
        if ($bytes === false || $bytes === '') {
            throw new OpenPgpCryptoException('OpenPGP operation failed: empty package');
        }
        $pass = PassphraseEncoding::nfc($request->request->getString('passphrase'));
        $preview = $pass !== ''
            ? $this->importer->previewWithPassphrase($bytes, $pass)
            : $this->previewWithSiteSecret($bytes);
        SessionUtil::setSession('openpgp_import_preview', [
            'sha' => $preview->packageSha3_512,
            'manifest' => $preview->manifest->toJson(),
            'files' => array_map(base64_encode(...), $preview->files),
            'signer' => $preview->signerFingerprint,
        ]);
        return [
            'preview' => $preview,
            'flash' => 'Package opened. Select the patient by hand, then confirm import. No automatic patient match is performed.',
        ];
    }

    /**
     * @return array{flash: string}
     */
    private function importConfirm(Request $request): array
    {
        $pid = $request->request->getInt('pid');
        if ($pid <= 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: patient must be selected manually');
        }
        if (!$this->patientExists($pid)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: patient not found');
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $stored = $session->get('openpgp_import_preview');
        if (!is_array($stored)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no import preview in session');
        }
        $manifestJson = is_string($stored['manifest'] ?? null) ? (string) $stored['manifest'] : '';
        $sha = is_string($stored['sha'] ?? null) ? (string) $stored['sha'] : '';
        $postedSha = $request->request->getString('preview_sha');
        if ($sha === '' || $postedSha === '' || !hash_equals($sha, $postedSha)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: preview does not match this package');
        }
        $signer = is_string($stored['signer'] ?? null) && $stored['signer'] !== ''
            ? (string) $stored['signer']
            : null;
        $filesRaw = is_array($stored['files'] ?? null) ? $stored['files'] : [];
        $files = [];
        foreach ($filesRaw as $path => $b64) {
            if (!is_string($path) || !is_string($b64)) {
                continue;
            }
            try {
                $decoded = Base64::decode($b64, true);
            } catch (\RangeException) {
                continue;
            }
            $files[$path] = $decoded;
        }
        $manifest = \OpenEMR\Modules\OpenPgp\Transfer\TransferManifest::fromJson($manifestJson);
        $preview = TransferImportPreview::fromParsed($manifest, $files, $sha, $signer);
        $this->importer->assertSignerStillTrusted($signer);
        // Store files through Document::createDocument — caller supplies pid by hand.
        $storedIds = $this->storeImportedFiles($preview, $pid);
        try {
            $this->importer->recordImportAudit($preview, $pid, $this->authUserId(), $signer);
        } catch (OpenPgpCryptoException $e) {
            $this->deactivateImportedDocuments($storedIds, $pid);
            throw $e;
        } catch (SqlQueryException $e) {
            $this->deactivateImportedDocuments($storedIds, $pid);
            throw new OpenPgpCryptoException('OpenPGP operation failed: import audit', 0, $e);
        }
        SessionUtil::unsetSession('openpgp_import_preview');
        return ['flash' => 'Import recorded for patient ' . $pid . '. Review stored documents.'];
    }

    private function previewWithSiteSecret(string $bytes): TransferImportPreview
    {
        $site = $this->keys->getSiteKey();
        if ($site === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: passphrase or site secret required');
        }
        return $this->importer->previewWithSecret($bytes, $site);
    }

    private function patientExists(int $pid): bool
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `pid` FROM `patient_data` WHERE `pid` = ? LIMIT 1',
            [$pid],
        );
        return is_array($row) && $row !== [];
    }

    /**
     * @return list<TransferFile>
     */
    private function filesFromUpload(Request $request): array
    {
        $upload = $request->files->get('payload');
        if (!is_object($upload) || !method_exists($upload, 'getPathname')) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: payload file required');
        }
        /** @var \Symfony\Component\HttpFoundation\File\UploadedFile $upload */
        $bytes = file_get_contents($upload->getPathname());
        if ($bytes === false) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: read payload');
        }
        $name = $upload->getClientOriginalName();
        if ($name === '' || str_contains($name, '..') || str_contains($name, '/')) {
            $name = 'document.bin';
        }
        return [new TransferFile('docs/' . $name, $bytes)];
    }

    /**
     * @return list<int>
     */
    private function storeImportedFiles(TransferImportPreview $preview, int $pid): array
    {
        if (!class_exists(\Document::class)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: document storage unavailable');
        }
        $storedIds = [];
        foreach ($preview->files as $path => $contents) {
            $base = basename($path);
            if ($base === '' || $base === 'manifest.json') {
                continue;
            }
            $doc = new \Document();
            $data = $contents;
            $result = $doc->createDocument(
                (string) $pid,
                0,
                $base,
                'application/octet-stream',
                $data,
            );
            if ($this->documentStoredRemotely()) {
                $this->clearDocumentStoredRemotely();
                continue;
            }
            // Local store returns '' on success. A non-empty string is an error.
            if ($result !== '') {
                ServiceContainer::getLogger()->error('OpenPGP import document store failed', [
                    'path' => $path,
                    'pid' => $pid,
                ]);
                $this->deactivateImportedDocuments($storedIds, $pid);
                throw new OpenPgpCryptoException('OpenPGP operation failed: document store');
            }
            $idRaw = $doc->get_id();
            $id = (is_int($idRaw) || (is_string($idRaw) && ctype_digit($idRaw))) ? (int) $idRaw : 0;
            if ($id <= 0) {
                ServiceContainer::getLogger()->error('OpenPGP import document id missing after store', [
                    'path' => $path,
                    'pid' => $pid,
                ]);
                $this->deactivateImportedDocuments($storedIds, $pid);
                throw new OpenPgpCryptoException('OpenPGP operation failed: document store');
            }
            $storedIds[] = $id;
        }
        return $storedIds;
    }

    /**
     * @param list<int> $documentIds
     */
    private function deactivateImportedDocuments(array $documentIds, int $pid): void
    {
        foreach ($documentIds as $documentId) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `documents` SET `activity` = ? WHERE `id` = ? AND `foreign_id` = ?',
                [0, $documentId, $pid],
            );
        }
    }

    private function documentStoredRemotely(): bool
    {
        $flag = OEGlobalsBag::getInstance()->get('documentStoredRemotely');
        return !in_array($flag, [null, false, 0, 0.0, '', '0', []], true);
    }

    private function clearDocumentStoredRemotely(): void
    {
        OEGlobalsBag::getInstance()->remove('documentStoredRemotely');
    }

    private function authUserId(): int
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $raw = $session->get('authUserID');
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw)) {
            return (int) $raw;
        }
        return 0;
    }
}
