<?php

/**
 * Default symmetric packages must decrypt with a non-GnuPG OpenPGP tool.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Modules\OpenPgp\Crypto\S2kCapability;
    use OpenEMR\Modules\OpenPgp\Crypto\SymmetricEncryptor;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Process\Process;

    #[Group('isolated')]
    final class SymmetricInteropTest extends TestCase
    {
        public function testDefaultPackageDecryptsWithNonGnuPgTool(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $tool = $this->findNonGnuPgDecryptor();
            if ($tool === null) {
                $this->markTestSkipped('neither sq nor rnp available for interop decrypt');
            }

            $plaintext = "openemr-openpgp-interop\nline-two\n";
            $passphrase = 'correct-horse-battery-staple';
            $cap = new S2kCapability();
            $method = $cap->defaultMethod();
            $ciphertext = (new SymmetricEncryptor($gpg, $cap))->encrypt($plaintext, $passphrase, $method);

            $this->assertStringContainsString('BEGIN PGP MESSAGE', $ciphertext);
            $this->assertStringNotContainsString('--force-aead', implode(' ', $cap->symmetricEncryptArgs($method)));

            $recovered = $this->decryptWith($tool, $ciphertext, $passphrase);
            $this->assertSame($plaintext, $recovered);

            fwrite(STDERR, "\nSymmetricInterop decrypted with: " . $tool['name']
                . ' using S2K method ' . $method->value . "\n");
        }

        /**
         * @return null|array{name: string, binary: string, kind: 'sq'|'rnp'}
         */
        private function findNonGnuPgDecryptor(): ?array
        {
            foreach ([['sq', 'sq'], ['rnp', 'rnp']] as [$name, $bin]) {
                $which = new Process(['sh', '-c', 'command -v ' . escapeshellarg($bin)]);
                $which->run();
                $path = trim($which->getOutput());
                if ($path !== '' && is_executable($path)) {
                    return ['name' => $name, 'binary' => $path, 'kind' => $name === 'sq' ? 'sq' : 'rnp'];
                }
            }
            return null;
        }

        /**
         * @param array{name: string, binary: string, kind: 'sq'|'rnp'} $tool
         */
        private function decryptWith(array $tool, string $ciphertext, string $passphrase): string
        {
            $dir = sys_get_temp_dir() . '/openpgp-interop-' . bin2hex(random_bytes(4));
            mkdir($dir, 0700);
            try {
                $msg = $dir . '/msg.asc';
                $out = $dir . '/out.bin';
                $pwFile = $dir . '/pw';
                file_put_contents($msg, $ciphertext);
                // sequoia uses the entire password-file contents as the password
                // (including a trailing newline would make the password wrong).
                file_put_contents($pwFile, $passphrase);
                if ($tool['kind'] === 'sq') {
                    $process = new Process(
                        [
                            $tool['binary'],
                            '--password-file', $pwFile,
                            '--cert-store=none',
                            '--key-store=none',
                            'decrypt',
                            '--output', $out,
                            $msg,
                        ],
                        null,
                        null,
                        null,
                        60,
                    );
                } else {
                    $process = new Process(
                        [
                            $tool['binary'],
                            '--decrypt',
                            '--password=' . $passphrase,
                            '--output=' . $out,
                            $msg,
                        ],
                        null,
                        null,
                        null,
                        60,
                    );
                }
                $process->run();
                $this->assertTrue(
                    $process->isSuccessful(),
                    $tool['name'] . ' decrypt failed: ' . $process->getErrorOutput() . $process->getOutput()
                );
                $data = file_get_contents($out);
                $this->assertNotFalse($data);
                return $data;
            } finally {
                array_map(unlink(...), glob($dir . '/*') ?: []);
                @rmdir($dir);
            }
        }
    }
}
