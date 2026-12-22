<?php

/**
 * Detached signing via the gpg binary (Symfony Process, argv array only).
 *
 * Passphrase is supplied on stdin with --passphrase-fd 0 and
 * --pinentry-mode loopback — never on argv.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use Throwable;

final readonly class GpgBinarySigner implements SignerInterface
{
    public function __construct(
        private string $gpgBinary,
    ) {
    }

    public function signDetached(string $payload, string $secretKeyArmored, string $passphrase): string
    {
        $home = GpgHome::createTemporary();
        try {
            $this->importKey($home, $secretKeyArmored);
            $payloadFile = $home->path . '/payload.bin';
            if (file_put_contents($payloadFile, $payload) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write payload');
            }
            // Passphrase on fd 0 (stdin), never argv.
            [$code, $stdout, $stderr] = $home->run($this->gpgBinary, [
                '--batch',
                '--yes',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--detach-sign',
                '--armor',
                '--output', '-',
                $payloadFile,
            ], $passphrase . "\n");
            if ($code !== 0 || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg detach-sign');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg detach-sign');
        } finally {
            $home->destroy();
        }
    }

    private function importKey(GpgHome $home, string $armored): void
    {
        [$code, , $stderr] = $home->run($this->gpgBinary, [
            '--batch',
            '--yes',
            '--import',
        ], $armored);
        if ($code !== 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg import');
        }
    }
}
