<?php

/**
 * Isolated Crypto Test
 *
 * Tests BC\Crypto\Crypto class methods using CryptoFixtureManager test vectors.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC\Crypto;

use OpenEMR\BC\Crypto\Crypto;
use OpenEMR\BC\Crypto\Key;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\KeySource;
use OpenEMR\Common\Crypto\KeyVersion;
use OpenEMR\Encryption\Cipher\Aes256CbcHmacSha256;
use OpenEMR\Encryption\Cipher\Aes256CbcHmacSha384;
use OpenEMR\Encryption\Cipher\Aes256CbcNoHmac;
use OpenEMR\Encryption\Keys\Keychain;
use OpenEMR\Encryption\Keys\KeyMaterial;
use OpenEMR\Tests\Fixtures\CryptoFixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @deprecated The SUT is deprecated
 */
final class CryptoTest extends TestCase
{
    private CryptoFixtureManager $fixtures;
    private Keychain $keychain;
    private Crypto $crypto;

    protected function setUp(): void
    {
        $this->fixtures = new CryptoFixtureManager('/dev/null');
        $this->keychain = $this->buildKeychain();
        $this->crypto = new Crypto(
            keychain: $this->keychain,
            logger: new NullLogger(),
            shouldEncryptForFilesystem: true,
            shouldEncryptForDatabase: true,
        );
    }

    private function buildKeychain(): Keychain
    {
        $keychain = new Keychain();

        // v1: AES-256-CBC without HMAC
        $keychain->registerCipher(
            Key::v1->getId(),
            new Aes256CbcNoHmac(new KeyMaterial($this->fixtures->getTestKey('one'))),
        );

        // v2/v3: AES-256-CBC with HMAC-SHA256
        $keychain->registerCipher(
            Key::v2->getId(),
            new Aes256CbcHmacSha256(
                key: new KeyMaterial($this->fixtures->getTestKey('twoa')),
                hmacKey: new KeyMaterial($this->fixtures->getTestKey('twob')),
            ),
        );

        // v4+: AES-256-CBC with HMAC-SHA384
        foreach (['four', 'five', 'six', 'seven'] as $version) {
            foreach ([KeySource::Drive, KeySource::Database] as $keySource) {
                $keychain->registerCipher(
                    Key::fromCryptoGen(
                        KeyVersion::fromString($version),
                        $keySource,
                    )->getId(),
                    new Aes256CbcHmacSha384(
                        key: new KeyMaterial($this->fixtures->getTestKey($version . 'a')),
                        hmacKey: new KeyMaterial($this->fixtures->getTestKey($version . 'b')),
                    ),
                );
            }
        }

        return $keychain;
    }

    public function testEncryptStandardReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->encryptStandard(null));
    }

    public function testEncryptStandardReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->encryptStandard(''));
    }

    public function testEncryptStandardProducesVersionSevenPrefix(): void
    {
        $encrypted = $this->crypto->encryptStandard('test data');

        self::assertStringStartsWith('007', $encrypted);
    }

    public function testEncryptStandardProducesDecryptableOutput(): void
    {
        $plaintext = CryptoFixtureManager::PLAINTEXT;

        $encrypted = $this->crypto->encryptStandard($plaintext);
        $decrypted = $this->crypto->decryptStandard($encrypted);

        self::assertSame($plaintext, $decrypted);
    }

    public function testEncryptStandardProducesDifferentOutputEachCall(): void
    {
        $plaintext = 'test data';

        $encrypted1 = $this->crypto->encryptStandard($plaintext);
        $encrypted2 = $this->crypto->encryptStandard($plaintext);

        // Different IVs should produce different ciphertext
        self::assertNotSame($encrypted1, $encrypted2);

        // But both should decrypt to the same value
        self::assertSame($plaintext, $this->crypto->decryptStandard($encrypted1));
        self::assertSame($plaintext, $this->crypto->decryptStandard($encrypted2));
    }

    public function testDecryptStandardReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->decryptStandard(null));
    }

    public function testDecryptStandardReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->decryptStandard(''));
    }

    /**
     * @return iterable<string, array{version: int}>
     *
     * @codeCoverageIgnore
     */
    public static function versionProvider(): iterable
    {
        yield 'version 1' => ['version' => 1];
        yield 'version 2' => ['version' => 2];
        yield 'version 3' => ['version' => 3];
        yield 'version 4' => ['version' => 4];
        yield 'version 5' => ['version' => 5];
        yield 'version 6' => ['version' => 6];
        yield 'version 7' => ['version' => 7];
    }

    #[DataProvider('versionProvider')]
    public function testDecryptStandardDecryptsKnownCiphertext(int $version): void
    {
        $ciphertext = $this->fixtures->getCiphertext($version);

        $decrypted = $this->crypto->decryptStandard($ciphertext);

        self::assertSame(CryptoFixtureManager::PLAINTEXT, $decrypted);
    }

    public function testDecryptStandardReturnsFalseForInvalidData(): void
    {
        $result = $this->crypto->decryptStandard('not valid encrypted data');

        self::assertFalse($result);
    }

    public function testDecryptStandardReturnsFalseForTamperedCiphertext(): void
    {
        $ciphertext = $this->fixtures->getCiphertext(7);
        // Tamper with the ciphertext (after the 3-byte prefix)
        $tampered = substr($ciphertext, 0, 10) . 'X' . substr($ciphertext, 11);

        $result = $this->crypto->decryptStandard($tampered);

        self::assertFalse($result);
    }

    public function testDecryptStandardRespectsMinimumVersion(): void
    {
        // v4 ciphertext should fail with minimumVersion=5
        $ciphertextV4 = $this->fixtures->getCiphertext(4);

        $result = $this->crypto->decryptStandard($ciphertextV4, minimumVersion: 5);

        self::assertFalse($result);
    }

    public function testDecryptStandardAllowsAtMinimumVersion(): void
    {
        // v5 ciphertext should succeed with minimumVersion=5
        $ciphertextV5 = $this->fixtures->getCiphertext(5);

        $result = $this->crypto->decryptStandard($ciphertextV5, minimumVersion: 5);

        self::assertSame(CryptoFixtureManager::PLAINTEXT, $result);
    }

    public function testDecryptStandardAllowsAboveMinimumVersion(): void
    {
        // v7 ciphertext should succeed with minimumVersion=5
        $ciphertextV7 = $this->fixtures->getCiphertext(7);

        $result = $this->crypto->decryptStandard($ciphertextV7, minimumVersion: 5);

        self::assertSame(CryptoFixtureManager::PLAINTEXT, $result);
    }

    public function testCryptCheckStandardReturnsFalseForNull(): void
    {
        self::assertFalse($this->crypto->cryptCheckStandard(null));
    }

    public function testCryptCheckStandardReturnsFalseForInvalidFormat(): void
    {
        self::assertFalse($this->crypto->cryptCheckStandard('not encrypted'));
    }

    public function testCryptCheckStandardReturnsFalseForEmptyString(): void
    {
        self::assertFalse($this->crypto->cryptCheckStandard(''));
    }

    #[DataProvider('versionProvider')]
    public function testCryptCheckStandardReturnsTrueForValidCiphertext(int $version): void
    {
        $ciphertext = $this->fixtures->getCiphertext($version);

        self::assertTrue($this->crypto->cryptCheckStandard($ciphertext));
    }

    public function testMalformedPayloadIsRecognizedAndFailsDecryption(): void
    {
        $malformed = '007' . 'not base64!';

        self::assertTrue($this->crypto->cryptCheckStandard($malformed));
        self::assertFalse($this->crypto->decryptStandard($malformed));
    }

    public function testCryptCheckStandardReturnsTrueForFreshlyEncryptedData(): void
    {
        $encrypted = $this->crypto->encryptStandard('test data');

        self::assertTrue($this->crypto->cryptCheckStandard($encrypted));
    }

    public function testEncryptForDatabaseReturnsEncryptedString(): void
    {
        $plaintext = 'test data for encryption';

        $encrypted = $this->crypto->encryptForDatabase($plaintext);

        self::assertNotSame($plaintext, $encrypted);
        self::assertStringStartsWith('007', $encrypted);
    }

    public function testEncryptForDatabaseReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->encryptForDatabase(null));
    }

    public function testEncryptForDatabaseReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->encryptForDatabase(''));
    }

    public function testDecryptFromDatabaseDecryptsEncryptedValue(): void
    {
        $plaintext = 'encrypted test data';
        $encrypted = $this->crypto->encryptForDatabase($plaintext);

        $result = $this->crypto->decryptFromDatabase($encrypted);

        self::assertSame($plaintext, $result);
    }

    public function testDecryptFromDatabasePassesThroughPlaintext(): void
    {
        $plaintext = 'this is not encrypted';

        $result = $this->crypto->decryptFromDatabase($plaintext);

        self::assertSame($plaintext, $result);
    }

    public function testDecryptFromDatabaseReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->decryptFromDatabase(null));
    }

    public function testDecryptFromDatabaseReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->decryptFromDatabase(''));
    }

    public function testDecryptFromDatabaseThrowsOnCorruptedCiphertext(): void
    {
        $encrypted = $this->crypto->encryptForDatabase('test data');

        // Corrupt the actual binary data by decoding, flipping a bit, and re-encoding.
        // This guarantees corruption regardless of the random encryption output.
        $prefix = substr($encrypted, 0, 3);
        $base64Part = substr($encrypted, 3);
        $binary = \ParagonIE\ConstantTime\Base64::decode($base64Part, true);
        $binary[10] = chr(ord($binary[10]) ^ 0x01);
        $tampered = $prefix . base64_encode($binary);

        $this->expectException(CryptoGenException::class);

        $this->crypto->decryptFromDatabase($tampered);
    }

    public function testEncryptForDatabaseRoundTrip(): void
    {
        $plaintext = CryptoFixtureManager::PLAINTEXT;

        $encrypted = $this->crypto->encryptForDatabase($plaintext);
        $decrypted = $this->crypto->decryptFromDatabase($encrypted);

        self::assertSame($plaintext, $decrypted);
    }

    public function testEncryptForFilesystemReturnsEncryptedString(): void
    {
        $plaintext = 'test data for filesystem encryption';

        $encrypted = $this->crypto->encryptForFilesystem($plaintext);

        self::assertNotSame($plaintext, $encrypted);
        self::assertStringStartsWith('007', $encrypted);
    }

    public function testEncryptForFilesystemReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->encryptForFilesystem(null));
    }

    public function testEncryptForFilesystemReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->encryptForFilesystem(''));
    }

    public function testEncryptForFilesystemPassesThroughPlaintextWhenDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: false,
            shouldEncryptForFilesystem: false,
        );
        $plaintext = 'plaintext data that should not be encrypted';

        $result = $crypto->encryptForFilesystem($plaintext);

        self::assertSame($plaintext, $result);
    }

    public function testDecryptFromFilesystemDecryptsEncryptedValue(): void
    {
        $plaintext = 'encrypted filesystem test data';
        $encrypted = $this->crypto->encryptForFilesystem($plaintext);

        $result = $this->crypto->decryptFromFilesystem($encrypted);

        self::assertSame($plaintext, $result);
    }

    public function testDecryptFromFilesystemPassesThroughPlaintext(): void
    {
        $plaintext = 'this is not encrypted';

        $result = $this->crypto->decryptFromFilesystem($plaintext);

        self::assertSame($plaintext, $result);
    }

    public function testDecryptFromFilesystemReturnsEmptyStringForNull(): void
    {
        self::assertSame('', $this->crypto->decryptFromFilesystem(null));
    }

    public function testDecryptFromFilesystemReturnsEmptyStringForEmptyString(): void
    {
        self::assertSame('', $this->crypto->decryptFromFilesystem(''));
    }

    public function testDecryptFromFilesystemThrowsOnCorruptedCiphertext(): void
    {
        $encrypted = $this->crypto->encryptForFilesystem('test data');

        $prefix = substr($encrypted, 0, 3);
        $base64Part = substr($encrypted, 3);
        $binary = \ParagonIE\ConstantTime\Base64::decode($base64Part, true);
        $binary[10] = chr(ord($binary[10]) ^ 0x01);
        $tampered = $prefix . base64_encode($binary);

        $this->expectException(CryptoGenException::class);

        $this->crypto->decryptFromFilesystem($tampered);
    }

    public function testEncryptForFilesystemRoundTrip(): void
    {
        $plaintext = CryptoFixtureManager::PLAINTEXT;

        $encrypted = $this->crypto->encryptForFilesystem($plaintext);
        $decrypted = $this->crypto->decryptFromFilesystem($encrypted);

        self::assertSame($plaintext, $decrypted);
    }

    public function testEncryptForDatabasePassesThroughPlaintextWhenDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: false,
            shouldEncryptForFilesystem: true,
        );
        $plaintext = 'plaintext data that should not be encrypted';

        $result = $crypto->encryptForDatabase($plaintext);

        self::assertSame($plaintext, $result, 'Should pass through plaintext when database encryption is disabled');
    }

    public function testIsDatabaseValueLatestReturnsTrueForEmptyString(): void
    {
        self::assertTrue(
            $this->crypto->isDatabaseValueLatest(''),
            'Empty string is always considered latest',
        );
    }

    public function testIsDatabaseValueLatestReturnsTrueForCurrentVersionEncrypted(): void
    {
        $ciphertext = $this->fixtures->getCiphertext(7);

        self::assertTrue(
            $this->crypto->isDatabaseValueLatest($ciphertext),
            'Value encrypted with current version should be latest when encryption is enabled',
        );
    }

    public function testIsDatabaseValueLatestReturnsFalseForOldVersionEncrypted(): void
    {
        $oldVersionCiphertext = $this->fixtures->getCiphertext(4);

        self::assertFalse(
            $this->crypto->isDatabaseValueLatest($oldVersionCiphertext),
            'Value encrypted with old version should not be latest',
        );
    }

    public function testIsDatabaseValueLatestReturnsFalseForPlaintextWhenEncryptionEnabled(): void
    {
        self::assertFalse(
            $this->crypto->isDatabaseValueLatest('unencrypted plaintext'),
            'Plaintext should not be latest when encryption is enabled',
        );
    }

    public function testIsDatabaseValueLatestReturnsTrueForPlaintextWhenEncryptionDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: false,
            shouldEncryptForFilesystem: true,
        );

        self::assertTrue(
            $crypto->isDatabaseValueLatest('unencrypted plaintext'),
            'Plaintext should be latest when encryption is disabled',
        );
    }

    public function testIsDatabaseValueLatestReturnsFalseForEncryptedWhenEncryptionDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: false,
            shouldEncryptForFilesystem: true,
        );
        $ciphertext = $this->fixtures->getCiphertext(7);

        self::assertFalse(
            $crypto->isDatabaseValueLatest($ciphertext),
            'Encrypted value should not be latest when encryption is disabled',
        );
    }

    public function testIsFilesystemValueLatestReturnsTrueForEmptyString(): void
    {
        self::assertTrue(
            $this->crypto->isFilesystemValueLatest(''),
            'Empty string is always considered latest',
        );
    }

    public function testIsFilesystemValueLatestReturnsTrueForCurrentVersionEncrypted(): void
    {
        $ciphertext = $this->fixtures->getCiphertext(7);

        self::assertTrue(
            $this->crypto->isFilesystemValueLatest($ciphertext),
            'Value encrypted with current version should be latest when encryption is enabled',
        );
    }

    public function testIsFilesystemValueLatestReturnsFalseForOldVersionEncrypted(): void
    {
        $oldVersionCiphertext = $this->fixtures->getCiphertext(4);

        self::assertFalse(
            $this->crypto->isFilesystemValueLatest($oldVersionCiphertext),
            'Value encrypted with old version should not be latest',
        );
    }

    public function testIsFilesystemValueLatestReturnsFalseForPlaintextWhenEncryptionEnabled(): void
    {
        self::assertFalse(
            $this->crypto->isFilesystemValueLatest('unencrypted plaintext'),
            'Plaintext should not be latest when encryption is enabled',
        );
    }

    public function testIsFilesystemValueLatestReturnsTrueForPlaintextWhenEncryptionDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: true,
            shouldEncryptForFilesystem: false,
        );

        self::assertTrue(
            $crypto->isFilesystemValueLatest('unencrypted plaintext'),
            'Plaintext should be latest when encryption is disabled',
        );
    }

    public function testIsFilesystemValueLatestReturnsFalseForEncryptedWhenEncryptionDisabled(): void
    {
        $crypto = new Crypto(
            $this->keychain,
            new NullLogger(),
            shouldEncryptForDatabase: true,
            shouldEncryptForFilesystem: false,
        );
        $ciphertext = $this->fixtures->getCiphertext(7);

        self::assertFalse(
            $crypto->isFilesystemValueLatest($ciphertext),
            'Encrypted value should not be latest when encryption is disabled',
        );
    }
}
