<?php

/**
 * Sign-then-encrypt OpenPGP packages via gpg (--throw-keyids for pubkey mode).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use Composer\Pcre\Preg;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
use Throwable;

final readonly class GpgPackageCryptor
{
    public function __construct(
        private string $gpgBinary,
        private S2kCapability $s2k = new S2kCapability(),
    ) {
    }

    /**
     * Sign plaintext with the sender secret key, then encrypt to recipient
     * public key(s) with --throw-keyids. Optionally also encrypt to sender.
     *
     * @param list<string> $recipientPublicKeysArmored
     *
     * @throws OpenPgpCryptoException
     */
    public function signAndEncryptToRecipients(
        string $plaintext,
        string $senderSecretArmored,
        string $senderPassphrase,
        array $recipientPublicKeysArmored,
        bool $alsoEncryptToSenderPublic = false,
        ?string $senderPublicArmored = null,
    ): string {
        if ($recipientPublicKeysArmored === []) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no recipients');
        }
        $home = GpgHome::createTemporary();
        try {
            $this->import($home, $senderSecretArmored);
            $recipientFiles = [];
            $i = 0;
            foreach ($recipientPublicKeysArmored as $pub) {
                $path = $home->path . '/recipient-' . $i . '.asc';
                if (file_put_contents($path, $pub) === false) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: write recipient key');
                }
                $this->import($home, $pub);
                $recipientFiles[] = $path;
                $i++;
            }
            if ($alsoEncryptToSenderPublic) {
                if ($senderPublicArmored === null || $senderPublicArmored === '') {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: sender public key required');
                }
                $path = $home->path . '/sender-pub.asc';
                if (file_put_contents($path, $senderPublicArmored) === false) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: write sender public key');
                }
                $this->import($home, $senderPublicArmored);
                $recipientFiles[] = $path;
            }
            // $recipientPublicKeysArmored is non-empty (checked above), so $recipientFiles is too.
            $inFile = $home->path . '/plain.bin';
            if (file_put_contents($inFile, $plaintext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write plaintext');
            }
            $args = [
                '--batch',
                '--yes',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--trust-model', 'always',
                '--throw-keyids',
                '--encrypt',
                '--sign',
                '--armor',
                '--output', '-',
            ];
            foreach ($recipientFiles as $path) {
                $args[] = '--recipient-file';
                $args[] = $path;
            }
            $args[] = $inFile;
            [$code, $stdout] = $home->run($this->gpgBinary, $args, $senderPassphrase . "\n");
            if ($code !== 0 || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg sign+encrypt');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg sign+encrypt');
        } finally {
            $home->destroy();
        }
    }

    /**
     * Sign plaintext, then symmetrically encrypt (password fallback).
     *
     * @throws OpenPgpCryptoException
     */
    public function signAndEncryptSymmetric(
        string $plaintext,
        string $senderSecretArmored,
        string $senderPassphrase,
        string $packagePassphrase,
        S2kMethod $method,
    ): string {
        $packagePassphrase = PassphraseEncoding::nfc($packagePassphrase);
        $home = GpgHome::createTemporary();
        try {
            $this->import($home, $senderSecretArmored);
            $inFile = $home->path . '/plain.bin';
            if (file_put_contents($inFile, $plaintext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write plaintext');
            }
            // Always sign then symmetrically encrypt as two steps so the
            // package passphrase alone unwraps the outer layer; the signature
            // is verified (or skip-verified) on the inner payload.
            return $this->signThenSymmetricTwoStep(
                $home,
                $inFile,
                $senderPassphrase,
                $packagePassphrase,
                $method,
            );
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg sign+symmetric');
        } finally {
            $home->destroy();
        }
    }

    /**
     * Decrypt a pubkey package with the recipient secret key.
     *
     * Optional trusted signer public keys are imported so VALIDSIG can be read
     * from the status file. Returns the plaintext and the signer fingerprint
     * when a valid signature was checked (null if unchecked / absent).
     *
     * @param list<string> $trustedSignerPublicKeysArmored
     * @return array{plaintext: string, signerFingerprint: ?string}
     *
     * @throws OpenPgpCryptoException
     * @throws OpenPgpVerificationException
     */
    public function decryptWithSecret(
        string $ciphertext,
        string $recipientSecretArmored,
        string $recipientPassphrase,
        array $trustedSignerPublicKeysArmored = [],
    ): array {
        $home = GpgHome::createTemporary();
        try {
            $this->import($home, $recipientSecretArmored);
            foreach ($trustedSignerPublicKeysArmored as $pub) {
                $this->import($home, $pub);
            }
            $inFile = $home->path . '/cipher.asc';
            $statusFile = $home->path . '/status.txt';
            if (file_put_contents($inFile, $ciphertext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write ciphertext');
            }
            [$code, $stdout] = $home->run($this->gpgBinary, [
                '--batch',
                '--yes',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--status-file', $statusFile,
                '--decrypt',
                '--output', '-',
                $inFile,
            ], $recipientPassphrase . "\n");
            // Exit 2: signature present but signer pubkey missing from this home.
            if (($code !== 0 && $code !== 2) || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg decrypt');
            }
            $status = is_readable($statusFile) ? (string) file_get_contents($statusFile) : '';
            $this->assertSignerStatusNotRevoked($status);
            return [
                'plaintext' => $stdout,
                'signerFingerprint' => $this->parseValidSignerFingerprint($status),
            ];
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg decrypt');
        } finally {
            $home->destroy();
        }
    }

    /**
     * @param list<string> $trustedSignerPublicKeysArmored
     * @return array{plaintext: string, signerFingerprint: ?string}
     *
     * @throws OpenPgpCryptoException
     * @throws OpenPgpVerificationException
     */
    public function decryptSymmetric(
        string $ciphertext,
        string $passphrase,
        array $trustedSignerPublicKeysArmored = [],
    ): array {
        $passphrase = PassphraseEncoding::nfc($passphrase);
        $home = GpgHome::createTemporary();
        try {
            foreach ($trustedSignerPublicKeysArmored as $pub) {
                $this->import($home, $pub);
            }
            $inFile = $home->path . '/cipher.asc';
            $statusFile = $home->path . '/status.txt';
            if (file_put_contents($inFile, $ciphertext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write ciphertext');
            }
            [$code, $stdout] = $home->run($this->gpgBinary, [
                '--batch',
                '--yes',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--status-file', $statusFile,
                '--decrypt',
                '--output', '-',
                $inFile,
            ], $passphrase . "\n");
            if ($code !== 0 || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg decrypt');
            }
            $status = is_readable($statusFile) ? (string) file_get_contents($statusFile) : '';
            $unwrapped = $this->unwrapSignedPayloadIfNeeded($home, $stdout, $statusFile);
            $statusAfter = is_readable($statusFile) ? (string) file_get_contents($statusFile) : $status;
            $this->assertSignerStatusNotRevoked($status);
            $this->assertSignerStatusNotRevoked($statusAfter);
            return [
                'plaintext' => $unwrapped,
                'signerFingerprint' => $this->parseValidSignerFingerprint($statusAfter) ?? $this->parseValidSignerFingerprint($status),
            ];
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg decrypt');
        } finally {
            $home->destroy();
        }
    }

    private function unwrapSignedPayloadIfNeeded(GpgHome $home, string $payload, string $statusFile): string
    {
        if (str_starts_with($payload, "PK\x03\x04") || str_starts_with($payload, "PK\x05\x06")) {
            return $payload;
        }
        $signedFile = $home->path . '/signed.bin';
        if (file_put_contents($signedFile, $payload) === false) {
            return $payload;
        }
        [$code, $stdout] = $home->run($this->gpgBinary, [
            '--batch',
            '--yes',
            '--status-file', $statusFile,
            '--decrypt',
            '--output', '-',
            $signedFile,
        ]);
        if ($code === 0 && $stdout !== '') {
            return $stdout;
        }
        // Fallback: extract without verifying if signer key was not imported.
        [$code2, $stdout2] = $home->run($this->gpgBinary, [
            '--batch',
            '--yes',
            '--skip-verify',
            '--decrypt',
            '--output', '-',
            $signedFile,
        ]);
        if ($code2 === 0 && $stdout2 !== '') {
            return $stdout2;
        }
        return $payload;
    }

    /**
     * GnuPG emits REVKEYSIG when the signing key has been revoked. VALIDSIG can
     * still appear, so this must be checked before treating the fingerprint as trusted.
     */
    private function assertSignerStatusNotRevoked(string $status): void
    {
        if (Preg::match('/^\[GNUPG:\] REVKEYSIG\b/mi', $status) === 1) {
            throw new OpenPgpVerificationException(VerificationFailureReason::RevokedKey);
        }
    }

    private function parseValidSignerFingerprint(string $status): ?string
    {
        // VALIDSIG: signing-key fpr, then later the primary-key fpr when present.
        if (
            Preg::match(
                '/^\[GNUPG:\] VALIDSIG ([A-F0-9]{40,})(?: \S+){8} ([A-F0-9]{40,})/mi',
                $status,
                $m,
            ) === 1
        ) {
            $primary = $m[2] ?? null;
            if (is_string($primary)) {
                return strtoupper($primary);
            }
        }
        if (Preg::match('/^\[GNUPG:\] VALIDSIG ([A-F0-9]{40,})/mi', $status, $m) === 1) {
            $fingerprint = $m[1] ?? null;
            return is_string($fingerprint) ? strtoupper($fingerprint) : null;
        }
        return null;
    }

    /**
     * List packets of a ciphertext (for --throw-keyids assertions in tests).
     */
    public function listPackets(string $ciphertext): string
    {
        $home = GpgHome::createTemporary();
        try {
            $inFile = $home->path . '/cipher.asc';
            file_put_contents($inFile, $ciphertext);
            [, $stdout] = $home->run($this->gpgBinary, [
                '--batch',
                '--list-packets',
                $inFile,
            ]);
            return $stdout;
        } finally {
            $home->destroy();
        }
    }

    private function signThenSymmetricTwoStep(
        GpgHome $home,
        string $inFile,
        string $senderPassphrase,
        string $packagePassphrase,
        S2kMethod $method,
    ): string {
        $signedFile = $home->path . '/signed.gpg';
        [$code] = $home->run($this->gpgBinary, [
            '--batch',
            '--yes',
            '--pinentry-mode', 'loopback',
            '--passphrase-fd', '0',
            '--sign',
            '--output', $signedFile,
            $inFile,
        ], $senderPassphrase . "\n");
        if ($code !== 0 || !is_readable($signedFile)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg sign');
        }
        $args = [
            '--batch',
            '--yes',
            '--pinentry-mode', 'loopback',
            '--passphrase-fd', '0',
            '--symmetric',
            '--armor',
            ...$this->s2k->symmetricEncryptArgs($method),
            '--output', '-',
            $signedFile,
        ];
        [$code2, $stdout] = $home->run($this->gpgBinary, $args, $packagePassphrase . "\n");
        if ($code2 !== 0 || $stdout === '') {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg symmetric');
        }
        return $stdout;
    }

    private function import(GpgHome $home, string $armored): void
    {
        [$code] = $home->run($this->gpgBinary, [
            '--batch',
            '--yes',
            '--import',
        ], $armored);
        if ($code !== 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg import');
        }
    }

}
