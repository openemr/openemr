<?php

/**
 * Verifies an OpenPGP key certification with gpg before it is stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

use Composer\Pcre\Preg;
use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
use Throwable;

final readonly class CertificationGpgVerifier
{
    public function __construct(
        private string $gpgBinary,
    ) {
    }

    /**
     * Import the signed public key (which must already carry the certification)
     * and the signer public key, then require a valid signature from the signer.
     *
     * @return array{signer: string, signed: string, notations: array<string, string>}
     */
    public function verifySignedKey(string $signedKeyArmored, string $signerPublicArmored): array
    {
        $home = GpgHome::createTemporary();
        try {
            $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $signerPublicArmored);
            $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $signedKeyArmored);
            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, [
                '--batch',
                '--status-fd', '1',
                '--check-sigs',
                '--with-colons',
            ]);
            $out = $stdout . "\n" . $stderr;
            if ($code !== 0 && !str_contains($out, 'VALIDSIG')) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            $validPrimary = '';
            if (Preg::match('/\[GNUPG:\]\s+VALIDSIG\s+([A-F0-9]{40,})\s+.*\s+([A-F0-9]{40,})\s*$/mi', $out, $m) === 1) {
                $primary = $m[2] ?? null;
                $validPrimary = is_string($primary) ? strtoupper($primary) : '';
            } elseif (Preg::match('/\[GNUPG:\]\s+VALIDSIG\s+([A-F0-9]{40,})/i', $out, $vs) === 1) {
                $primary = $vs[1] ?? null;
                $validPrimary = is_string($primary) ? strtoupper($primary) : '';
            } else {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            if ($validPrimary === '') {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            [, $signerOut] = $home->run($this->gpgBinary, [
                '--batch',
                '--with-colons',
                '--import-options', 'show-only',
                '--import',
            ], $signerPublicArmored);
            $signerFp = '';
            if (Preg::match('/^fpr:::::::::([A-F0-9]+):/mi', $signerOut, $sm) === 1) {
                $signerCapture = $sm[1] ?? null;
                $signerFp = is_string($signerCapture) ? strtoupper($signerCapture) : '';
            }
            [, $signedOut] = $home->run($this->gpgBinary, [
                '--batch',
                '--with-colons',
                '--import-options', 'show-only',
                '--import',
            ], $signedKeyArmored);
            $signedFp = '';
            if (Preg::match('/^fpr:::::::::([A-F0-9]+):/mi', $signedOut, $tm) === 1) {
                $signedCapture = $tm[1] ?? null;
                $signedFp = is_string($signedCapture) ? strtoupper($signedCapture) : '';
            }
            if ($signerFp === '' || $signedFp === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: certification fingerprints');
            }
            if ($validPrimary !== $signerFp && !str_ends_with($signerFp, $validPrimary)) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            $notations = [];
            if (Preg::matchAll('/^spk:.*?:(.*?):(.*?):/mi', $out, $nm) > 0) {
                foreach ($nm[1] as $i => $notationKey) {
                    $notationValue = $nm[2][$i] ?? null;
                    if (is_string($notationValue)) {
                        $notations[$notationKey] = $notationValue;
                    }
                }
            }
            return ['signer' => $signerFp, 'signed' => $signedFp, 'notations' => $notations];
        } catch (OpenPgpVerificationException | OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg check-sigs');
        } finally {
            $home->destroy();
        }
    }
}
