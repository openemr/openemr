<?php

/**
 * Decrypts and verifies an OpenPGP transfer package; checks manifest hashes.
 *
 * Does not match patients — that step is always manual.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;

final readonly class TransferPackageReader
{
    public function __construct(
        private GpgPackageCryptor $cryptor,
        private TransferInnerArchive $archive = new TransferInnerArchive(),
    ) {
    }

    /**
     * @return array{manifest: TransferManifest, files: array<string, string>, signerFingerprint: ?string}
     *
     * @throws OpenPgpCryptoException
     * @throws OpenPgpVerificationException
     */
    public function readWithRecipientSecret(
        string $ciphertext,
        SigningKeyMaterial $recipient,
        KeyRegistryInterface $trustedSigners,
        bool $allowUnverifiedSigner = false,
    ): array {
        $trustedPubs = [];
        foreach ($trustedSigners->all() as $rec) {
            $trustedPubs[] = $rec->armoredPublicKey;
        }
        $decrypted = $this->cryptor->decryptWithSecret(
            $ciphertext,
            $recipient->armoredSecretKey,
            $recipient->passphrase,
            $trustedPubs,
        );
        $this->assertTrustedSigner($decrypted['signerFingerprint'], $trustedSigners, $allowUnverifiedSigner);
        $parsed = $this->parseManifest($decrypted['plaintext']);
        $parsed['signerFingerprint'] = $decrypted['signerFingerprint'];
        return $parsed;
    }

    /**
     * @return array{manifest: TransferManifest, files: array<string, string>, signerFingerprint: ?string}
     *
     * @throws OpenPgpCryptoException
     * @throws OpenPgpVerificationException
     */
    public function readWithPassphrase(
        string $ciphertext,
        string $passphrase,
        KeyRegistryInterface $trustedSigners,
        bool $allowUnverifiedSigner = false,
    ): array {
        $trustedPubs = [];
        foreach ($trustedSigners->all() as $rec) {
            $trustedPubs[] = $rec->armoredPublicKey;
        }
        $decrypted = $this->cryptor->decryptSymmetric(
            $ciphertext,
            $passphrase,
            $trustedPubs,
        );
        $this->assertTrustedSigner($decrypted['signerFingerprint'], $trustedSigners, $allowUnverifiedSigner);
        $parsed = $this->parseManifest($decrypted['plaintext']);
        $parsed['signerFingerprint'] = $decrypted['signerFingerprint'];
        return $parsed;
    }

    /**
     * @return array{manifest: TransferManifest, files: array<string, string>, signerFingerprint: null}
     */
    private function parseManifest(string $innerBytes): array
    {
        $parsed = $this->archive->parse($innerBytes);
        $manifest = $parsed['manifest'];
        $files = $parsed['files'];
        $listed = [];
        foreach ($manifest->files as $entry) {
            $path = $entry['path'];
            $listed[$path] = true;
            $expected = strtolower($entry['sha3_512']);
            if (!isset($files[$path])) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: missing package file');
            }
            $actual = hash('sha3-512', $files[$path]);
            if (!hash_equals($expected, $actual)) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: package hash mismatch');
            }
        }
        foreach (array_keys($files) as $path) {
            if (!isset($listed[$path])) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: archive file missing from manifest');
            }
        }
        return [
            'manifest' => $manifest,
            'files' => $files,
            'signerFingerprint' => null,
        ];
    }

    private function assertTrustedSigner(
        ?string $signerFingerprint,
        KeyRegistryInterface $trustedSigners,
        bool $allowUnverifiedSigner,
    ): void {
        if ($allowUnverifiedSigner) {
            return;
        }
        if ($signerFingerprint === null || $signerFingerprint === '') {
            throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
        }
        $found = $trustedSigners->findByFingerprint($signerFingerprint);
        if ($found === null) {
            throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
        }
        if ($found->isRevoked()) {
            throw new OpenPgpVerificationException(VerificationFailureReason::RevokedKey);
        }
        if ($found->isExpired()) {
            throw new OpenPgpVerificationException(VerificationFailureReason::ExpiredKey);
        }
    }
}
