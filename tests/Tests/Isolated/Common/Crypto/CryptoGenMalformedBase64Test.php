<?php

/**
 * Tests that CryptoGen rejects ciphertext whose base64 body is malformed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Crypto;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\KeySource;
use OpenEMR\Common\Crypto\KeyVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CryptoGenMalformedBase64Test extends TestCase
{
    /**
     * @return iterable<string, array{KeyVersion}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function versionProvider(): iterable
    {
        yield 'current version (coreDecrypt)' => [KeyVersion::CURRENT];
        yield 'version two (aes256DecryptTwo)' => [KeyVersion::TWO];
    }

    #[DataProvider('versionProvider')]
    public function testMalformedBase64ThrowsAndLogs(KeyVersion $version): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Decryption failed: illegal characters in base64_encoded data');

        $cryptoGen = new class ($logger) extends CryptoGen {
            public function __construct(LoggerInterface $logger)
            {
                parent::__construct($logger, sys_get_temp_dir(), false, false);
            }

            protected function collectCryptoKey(KeyVersion $keyVersion, string $sub = "", KeySource $keySource = KeySource::Drive): string
            {
                return str_repeat($sub, 32);
            }
        };

        $this->expectException(CryptoGenException::class);
        $cryptoGen->decryptFromDatabase($version->toPaddedString() . 'not base64!');
    }
}
