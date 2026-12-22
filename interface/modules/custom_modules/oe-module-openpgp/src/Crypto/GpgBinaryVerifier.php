<?php

/**
 * Detached signature verification via gpg, gated by the key registry.
 *
 * All registry public keys are imported for the cryptographic check; policy
 * (unknown / revoked / expired) is applied after a VALIDSIG status line.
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
use DateTimeImmutable;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use Throwable;

final readonly class GpgBinaryVerifier implements VerifierInterface
{
    public function __construct(
        private string $gpgBinary,
        private ?DateTimeImmutable $clock = null,
    ) {
    }

    public function verifyDetached(
        string $payload,
        string $armoredSignature,
        KeyRegistryInterface $registry,
    ): void {
        $home = GpgHome::createTemporary();
        try {
            $payloadFile = $home->path . '/payload.bin';
            $sigFile = $home->path . '/sig.asc';
            if (file_put_contents($payloadFile, $payload) === false
                || file_put_contents($sigFile, $armoredSignature) === false
            ) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write verify inputs');
            }

            // Import every registered public key so VALIDSIG can succeed; policy
            // checks (revoked/expired/unknown) run after cryptography.
            foreach ($registry->all() as $rec) {
                $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $rec->armoredPublicKey);
            }

            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, [
                '--batch',
                '--status-fd', '1',
                '--verify',
                $sigFile,
                $payloadFile,
            ]);
            $status = $stdout . "\n" . $stderr;
            if (Preg::matchAll('/\[GNUPG:\]\s+VALIDSIG\s+(.+)$/mi', $status, $lines) === 0) {
                if (Preg::match('/\[GNUPG:\]\s+NO_PUBKEY\b/i', $status) === 1) {
                    throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
                }
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }

            $now = $this->clock ?? new DateTimeImmutable('now');
            $matched = null;
            foreach ($lines[1] as $fieldsLine) {
                $fps = [];
                if (Preg::matchAll('/\b([A-F0-9]{40})\b/i', $fieldsLine, $hex) > 0) {
                    foreach ($hex[1] as $fp) {
                        $fps[] = strtoupper($fp);
                    }
                }
                foreach ($fps as $fp) {
                    $record = $registry->findByFingerprint($fp);
                    if ($record !== null) {
                        $matched = $record;
                        break 2;
                    }
                }
            }

            if ($matched === null) {
                // Cryptographic verify succeeded against an imported key that is
                // not present in the registry (should be rare) — treat as unknown.
                throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
            }
            if ($matched->isRevoked($now)) {
                throw new OpenPgpVerificationException(VerificationFailureReason::RevokedKey);
            }
            if ($matched->isExpired($now)) {
                throw new OpenPgpVerificationException(VerificationFailureReason::ExpiredKey);
            }
            if ($code !== 0) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
        } catch (OpenPgpVerificationException | OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg verify');
        } finally {
            $home->destroy();
        }
    }
}
