<?php

/**
 * Generate throwaway OpenPGP keys in a temporary GNUPGHOME for tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp;

use Composer\Pcre\Preg;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Crypto\GpgHome;
use PHPUnit\Framework\Assert;

final class TestKeyFactory
{
    public static function gpgOrSkip(): string
    {
        $path = (new CryptoBackendDetector())->findGpgBinary();
        if ($path === null) {
            Assert::markTestSkipped('gpg 2.2+ not available');
        }
        return $path;
    }

    /**
     * @return array{fingerprint: string, public: string, secret: string, passphrase: string}
     */
    public static function generate(string $gpgBinary, string $email = 'openpgp-test@example.invalid', string $passphrase = 'test-pass-phrase'): array
    {
        $home = GpgHome::createTemporary();
        try {
            [$code, , $err] = $home->run($gpgBinary, [
                '--batch',
                '--passphrase-fd', '0',
                '--pinentry-mode', 'loopback',
                '--quick-generate-key',
                $email,
                'default',
                'default',
                '0',
            ], $passphrase . "\n");
            Assert::assertSame(0, $code, $err);

            [$c2, $out2, $err2] = $home->run($gpgBinary, ['--batch', '--with-colons', '--list-secret-keys']);
            Assert::assertSame(0, $c2, $err2);
            if (Preg::match('/^fpr:::::::::([A-F0-9]+):/m', $out2, $m) !== 1) {
                Assert::fail('fingerprint not found in secret key listing');
            }
            $fingerprint = $m[1] ?? null;
            if (!is_string($fingerprint)) {
                Assert::fail('fingerprint not found in secret key listing');
            }

            [$c3, $pub, $err3] = $home->run($gpgBinary, ['--batch', '--armor', '--export', $fingerprint]);
            Assert::assertSame(0, $c3, $err3);
            [$c4, $sec, $err4] = $home->run($gpgBinary, [
                '--batch',
                '--armor',
                '--pinentry-mode', 'loopback',
                '--passphrase-fd', '0',
                '--export-secret-keys',
                $fingerprint,
            ], $passphrase . "\n");
            Assert::assertSame(0, $c4, $err4);

            return [
                'fingerprint' => $fingerprint,
                'public' => $pub,
                'secret' => $sec,
                'passphrase' => $passphrase,
            ];
        } finally {
            $home->destroy();
        }
    }
}
