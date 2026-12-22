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
            if (preg_match('/\[GNUPG:\]\s+VALIDSIG\s+([A-F0-9]{40,})\s+.*\s+([A-F0-9]{40,})\s*$/mi', $out, $m) === 1) {
                $validPrimary = strtoupper($m[2]);
            } elseif (preg_match('/\[GNUPG:\]\s+VALIDSIG\s+([A-F0-9]{40,})/i', $out, $vs) === 1) {
                $validPrimary = strtoupper($vs[1]);
            } else {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            [, $signerOut] = $home->run($this->gpgBinary, [
                '--batch',
                '--with-colons',
                '--import-options', 'show-only',
                '--import',
            ], $signerPublicArmored);
            $signerFp = '';
            if (preg_match('/^fpr:::::::::([A-F0-9]+):/mi', $signerOut, $sm) === 1) {
                $signerFp = strtoupper($sm[1]);
            }
            [, $signedOut] = $home->run($this->gpgBinary, [
                '--batch',
                '--with-colons',
                '--import-options', 'show-only',
                '--import',
            ], $signedKeyArmored);
            $signedFp = '';
            if (preg_match('/^fpr:::::::::([A-F0-9]+):/mi', $signedOut, $tm) === 1) {
                $signedFp = strtoupper($tm[1]);
            }
            if ($signerFp === '' || $signedFp === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: certification fingerprints');
            }
            if ($validPrimary !== $signerFp && !str_ends_with($signerFp, $validPrimary)) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            $notations = [];
            if (preg_match_all('/^spk:.*?:(.*?):(.*?):/mi', $out, $nm, PREG_SET_ORDER) > 0) {
                foreach ($nm as $row) {
                    $notations[$row[1]] = $row[2];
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
