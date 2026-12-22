<?php

/**
 * Verifies a detached card signature and requires the signing key to belong to the user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use Composer\Pcre\Preg;
use OpenEMR\Modules\OpenPgp\Crypto\GpgBinaryVerifier;
use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
use OpenEMR\Modules\OpenPgp\Key\InMemoryKeyRegistry;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use Throwable;

final readonly class GpgChallengeVerifier implements ChallengeVerifierInterface
{
    public function __construct(
        private string $gpgBinary,
        private KeyRegistryInterface $registry,
    ) {
    }

    public function verify(string $payload, string $armoredSignature, array $allowedFingerprints): string
    {
        $subset = new InMemoryKeyRegistry();
        foreach ($allowedFingerprints as $fp) {
            $record = $this->registry->findByFingerprint($fp);
            if ($record !== null) {
                $subset->add($record);
            }
        }
        if ($subset->all() === []) {
            throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
        }
        $verifier = new GpgBinaryVerifier($this->gpgBinary);
        $verifier->verifyDetached($payload, $armoredSignature, $subset);
        $fp = $this->signingFingerprint($payload, $armoredSignature, $subset);
        $allowed = array_map(strtoupper(...), $allowedFingerprints);
        if (!in_array($fp, $allowed, true)) {
            throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
        }
        return $fp;
    }

    private function signingFingerprint(
        string $payload,
        string $armoredSignature,
        KeyRegistryInterface $registry,
    ): string {
        $home = GpgHome::createTemporary();
        try {
            $payloadFile = $home->path . '/payload.bin';
            $sigFile = $home->path . '/sig.asc';
            if (
                file_put_contents($payloadFile, $payload) === false
                || file_put_contents($sigFile, $armoredSignature) === false
            ) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write verify inputs');
            }
            foreach ($registry->all() as $rec) {
                $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $rec->armoredPublicKey);
            }
            [, $stdout, $stderr] = $home->run($this->gpgBinary, [
                '--batch',
                '--status-fd', '1',
                '--verify',
                $sigFile,
                $payloadFile,
            ]);
            $status = $stdout . "\n" . $stderr;
            if (Preg::match('/\[GNUPG:\]\s+VALIDSIG\s+([A-F0-9]{40,})/i', $status, $m) !== 1) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            $fingerprint = $m[1] ?? null;
            if (!is_string($fingerprint)) {
                throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
            }
            return strtoupper($fingerprint);
        } catch (OpenPgpVerificationException | OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg challenge fingerprint');
        } finally {
            $home->destroy();
        }
    }
}
