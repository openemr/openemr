<?php

/**
 * Encrypt sensitive notes to author and escrow public keys via gpg.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Notes;

use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use Throwable;

final readonly class GpgNoteEncryptor implements NoteEncryptorInterface
{
    public function __construct(
        private string $gpgBinary,
    ) {
    }

    public function encryptTo(string $plaintext, array $recipientPublicKeysArmored): string
    {
        if ($recipientPublicKeysArmored === []) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no note recipients');
        }
        $home = GpgHome::createTemporary();
        try {
            $args = [
                '--batch',
                '--yes',
                '--trust-model', 'always',
                '--encrypt',
                '--armor',
                '--output', '-',
            ];
            $i = 0;
            foreach ($recipientPublicKeysArmored as $pub) {
                $path = $home->path . '/recipient-' . $i . '.asc';
                if (file_put_contents($path, $pub) === false) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: write recipient key');
                }
                $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $pub);
                $args[] = '--recipient-file';
                $args[] = $path;
                $i++;
            }
            $inFile = $home->path . '/plain.bin';
            if (file_put_contents($inFile, $plaintext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write note');
            }
            $args[] = $inFile;
            [$code, $stdout] = $home->run($this->gpgBinary, $args);
            if ($code !== 0 || $stdout === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg encrypt note');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg encrypt note');
        } finally {
            $home->destroy();
        }
    }

    public function decryptWithSecret(string $ciphertext, string $armoredSecret, string $passphrase): string
    {
        $home = GpgHome::createTemporary();
        try {
            $home->run($this->gpgBinary, ['--batch', '--yes', '--import'], $armoredSecret);
            $inFile = $home->path . '/cipher.asc';
            if (file_put_contents($inFile, $ciphertext) === false) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: write ciphertext');
            }
            [$code, $stdout] = $home->run($this->gpgBinary, [
                '--batch',
                '--yes',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--decrypt',
                $inFile,
            ], $passphrase . "\n");
            if ($code !== 0) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: gpg decrypt note');
            }
            return $stdout;
        } catch (OpenPgpCryptoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'gpg decrypt note');
        } finally {
            $home->destroy();
        }
    }
}
