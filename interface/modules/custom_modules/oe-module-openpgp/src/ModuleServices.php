<?php

/**
 * Wires server-mode OpenPGP services for Bootstrap.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp;

use Document;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
use OpenEMR\Modules\OpenPgp\Crypto\SignerFactory;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\DbKeyRegistry;
use OpenEMR\Modules\OpenPgp\Key\DbVerifiedRecipientResolver;
use OpenEMR\Modules\OpenPgp\Listener\DocumentCreatedListener;
use OpenEMR\Modules\OpenPgp\Listener\DocumentEmailEncryptListener;
use OpenEMR\Modules\OpenPgp\Listener\DocumentIntegrityCheckListener;
use OpenEMR\Modules\OpenPgp\Listener\EsignFormCheckboxListener;
use OpenEMR\Modules\OpenPgp\Listener\EsignSignedListener;
use OpenEMR\Modules\OpenPgp\Listener\EsignVerifyListener;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Signature\DbSignatureRepository;
use OpenEMR\Modules\OpenPgp\Signature\DocumentSigner;
use OpenEMR\Modules\OpenPgp\Signature\EsignSigner;
use OpenEMR\Modules\OpenPgp\Signature\SignatureTargetType;
use OpenEMR\Modules\OpenPgp\Signature\SignatureVerifierService;
use OpenEMR\Modules\OpenPgp\Transfer\DbTransferAuditRepository;
use OpenEMR\Modules\OpenPgp\Transfer\PasswordFallbackPassphraseFactory;
use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;

final readonly class ModuleServices
{
    public function __construct(
        public DbKeyRegistry $keys,
        public DbSignatureRepository $signatures,
        public DocumentCreatedListener $documentCreated,
        public EsignSignedListener $esignSigned,
        public EsignFormCheckboxListener $esignFormCheckbox,
        public ?DocumentIntegrityCheckListener $integrityCheck,
        public ?EsignVerifyListener $esignVerify,
        public ?DocumentEmailEncryptListener $emailEncrypt = null,
    ) {
    }

    public static function create(
        CryptoBackendDetector $detector,
        OpenPgpModuleSettings $settings,
        ?CryptoInterface $crypto = null,
    ): self {
        $crypto ??= ServiceContainer::getCrypto();
        $keys = new DbKeyRegistry($crypto);
        $signatures = new DbSignatureRepository();
        $factory = new SignerFactory($detector);
        $signer = $factory->createSigner();
        $verifier = null;
        try {
            $verifier = $factory->createVerifier();
        } catch (OpenPgpCryptoException) {
            // PECL-only hosts can sign; verification and transfer still need gpg.
            $verifier = null;
        }

        $documentCreated = new DocumentCreatedListener(
            new DocumentSigner($signer, $keys, $signatures),
        );
        $esignSigned = new EsignSignedListener(
            new EsignSigner($signer, $keys, $signatures),
            $keys,
            CurrentRequest::get(),
        );
        $esignFormCheckbox = new EsignFormCheckboxListener($keys);
        $integrityCheck = null;
        $esignVerify = null;
        if ($verifier !== null) {
            $verifySvc = new SignatureVerifierService($signatures, $verifier, $keys, $settings);
            $integrityCheck = new DocumentIntegrityCheckListener(
                $verifySvc,
                static function (int $documentId): string {
                    $doc = new Document($documentId);
                    $data = $doc->get_data();
                    return is_string($data) ? $data : '';
                },
            );
            $esignVerify = new EsignVerifyListener(
                $verifySvc,
                static function (int|string $tableId, string $tableName) use ($signatures): array {
                    $ids = $signatures->findEsignSignatureIdsForTable($tableId, $tableName);
                    $out = [];
                    foreach ($ids as $signatureId) {
                        $rows = $signatures->findByTarget(SignatureTargetType::Esign, $signatureId);
                        foreach ($rows as $row) {
                            $payload = $row->payload;
                            if ($payload === null || $payload === '') {
                                continue;
                            }
                            $out[] = ['signatureId' => $signatureId, 'payload' => $payload];
                        }
                    }
                    return $out;
                },
            );
        }

        $emailEncrypt = null;
        $gpg = $detector->findGpgBinary();
        if ($gpg !== null) {
            $moduleRoot = dirname(__DIR__);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot($moduleRoot);
            $passwordFallback = new PasswordFallbackPassphraseFactory($settings, $catalog);
            $builder = new TransferPackageBuilder(
                new GpgPackageCryptor($gpg),
                $settings,
                $passwordFallback,
                gpgBinary: $gpg,
            );
            $audit = new DbTransferAuditRepository();
            $emailEncrypt = new DocumentEmailEncryptListener(
                $settings,
                new DbVerifiedRecipientResolver(),
                $keys,
                $builder,
                $audit,
                ServiceContainer::getLogger(),
                static function (): int {
                    $session = SessionWrapperFactory::getInstance()->getActiveSession();
                    $raw = $session->get('authUserID');
                    if (is_int($raw)) {
                        return $raw;
                    }
                    if (is_string($raw) && ctype_digit($raw)) {
                        return (int) $raw;
                    }
                    return 0;
                },
                static function (int|string $documentId): int {
                    try {
                        $id = is_int($documentId)
                            ? $documentId
                            : (ctype_digit($documentId) ? (int) $documentId : 0);
                        if ($id <= 0) {
                            return 0;
                        }
                        $doc = new Document($id);
                        $pid = $doc->get_foreign_id();
                        if (is_int($pid)) {
                            return $pid;
                        }
                        if (is_string($pid) && ctype_digit($pid)) {
                            return (int) $pid;
                        }
                    } catch (\Throwable $e) {
                        if (!($e instanceof \ErrorException)) {
                            return 0;
                        }
                        throw $e;
                    }
                    return 0;
                },
            );
        }

        return new self(
            $keys,
            $signatures,
            $documentCreated,
            $esignSigned,
            $esignFormCheckbox,
            $integrityCheck,
            $esignVerify,
            $emailEncrypt,
        );
    }
}
