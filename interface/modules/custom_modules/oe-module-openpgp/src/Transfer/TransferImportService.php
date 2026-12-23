<?php

/**
 * Decrypts a transfer package for preview and records import audit after manual patient match.
 *
 * Patient matching is never automatic — the caller must supply pid explicitly.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;

final readonly class TransferImportService
{
    public function __construct(
        private TransferPackageReader $reader,
        private TransferAuditRepositoryInterface $audit,
        private KeyRegistryInterface $trustedSigners,
    ) {
    }

    /**
     * @throws OpenPgpCryptoException
     */
    public function previewWithPassphrase(
        string $ciphertext,
        string $passphrase,
        bool $allowUnverifiedSigner = false,
    ): TransferImportPreview {
        $parsed = $this->reader->readWithPassphrase(
            $ciphertext,
            $passphrase,
            $this->trustedSigners,
            $allowUnverifiedSigner,
        );
        return TransferImportPreview::fromParsed(
            $parsed['manifest'],
            $parsed['files'],
            hash('sha3-512', $ciphertext),
            $parsed['signerFingerprint'],
        );
    }

    /**
     * @throws OpenPgpCryptoException
     */
    public function previewWithSecret(
        string $ciphertext,
        SigningKeyMaterial $recipient,
        bool $allowUnverifiedSigner = false,
    ): TransferImportPreview {
        $parsed = $this->reader->readWithRecipientSecret(
            $ciphertext,
            $recipient,
            $this->trustedSigners,
            $allowUnverifiedSigner,
        );
        return TransferImportPreview::fromParsed(
            $parsed['manifest'],
            $parsed['files'],
            hash('sha3-512', $ciphertext),
            $parsed['signerFingerprint'],
        );
    }

    /**
     * Re-check signer trust at confirm time in case the key was revoked or expired
     * after preview.
     *
     * @throws OpenPgpCryptoException
     */
    public function assertSignerStillTrusted(?string $signerFingerprint, bool $allowUnverifiedSigner = false): void
    {
        $this->reader->assertTrustedSigner(
            $signerFingerprint,
            $this->trustedSigners,
            $allowUnverifiedSigner,
        );
    }

    /**
     * Persist audit after the operator has chosen a patient by hand.
     */
    public function recordImportAudit(
        TransferImportPreview $preview,
        int $pid,
        int $userId,
        ?string $counterpartyFingerprint,
    ): int {
        if ($pid <= 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: patient must be selected manually');
        }
        if ($userId <= 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: user required for audit');
        }
        return $this->audit->record(new TransferAuditRecord(
            'import',
            'usb',
            $pid,
            $counterpartyFingerprint,
            $preview->packageSha3_512,
            $preview->manifest->toJson(),
            $userId,
        ));
    }
}
