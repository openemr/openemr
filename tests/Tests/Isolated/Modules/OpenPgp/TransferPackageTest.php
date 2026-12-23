<?php

/**
 * Phase 6 transfer package round-trip and gating tests.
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

    use Composer\Pcre\Preg;
    use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
    use OpenEMR\Modules\OpenPgp\Key\InMemoryKeyRegistry;
    use OpenEMR\Modules\OpenPgp\Key\PublicKeyRecord;
    use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Transfer\PasswordFallbackPassphraseFactory;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferFile;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageName;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageReader;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class TransferPackageTest extends TestCase
    {
        private static function moduleRoot(): string
        {
            return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp';
        }

        public function testPasswordFallbackUnavailableWithOnlyCandidateLanguages(): void
        {
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::PASSWORD_FALLBACK => '1',
                OpenPgpModuleSettings::PASSPHRASE_LANGUAGE => 'en-US',
            ]);
            $factory = new PasswordFallbackPassphraseFactory($settings, $catalog);
            $this->assertFalse($factory->isAvailable());
            $this->expectException(OpenPgpCryptoException::class);
            $factory->generate();
        }

        public function testPackageFilenameAndEmailCopyOmitPatientIdentifiers(): void
        {
            $patient = 'UniqueXylophonePatientQZ99';
            $dob = '1977-03-14';
            $pid = '424242';
            $name = TransferPackageName::generate();
            $this->assertMatchesRegularExpression('/^oe-transfer-[a-f0-9]{16}\.pgp$/', $name);
            $this->assertStringNotContainsString($patient, $name);
            $this->assertStringNotContainsString($dob, $name);
            $this->assertStringNotContainsString($pid, $name);
            $email = TransferPackageName::emailCopy();
            $blob = $email['subject'] . "\n" . $email['body'] . "\n" . $name;
            $this->assertStringNotContainsString($patient, $blob);
            $this->assertStringNotContainsString($dob, $blob);
            $this->assertStringNotContainsString($pid, $blob);
        }

        public function testRefuseExportToUnverifiedRecipient(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $sender = TestKeyFactory::generate($gpg, 'sender-xfer@example.invalid');
            $recipient = TestKeyFactory::generate($gpg, 'recip-xfer@example.invalid');
            $cryptor = new GpgPackageCryptor($gpg);
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::PASSWORD_FALLBACK => '',
            ]);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $builder = new TransferPackageBuilder(
                $cryptor,
                $settings,
                new PasswordFallbackPassphraseFactory($settings, $catalog),
                gpgBinary: $gpg,
            );
            $senderKey = new SigningKeyMaterial(
                $sender['fingerprint'],
                $sender['public'],
                $sender['secret'],
                $sender['passphrase'],
            );
            $this->expectException(OpenPgpCryptoException::class);
            $builder->buildForRecipient(
                [new TransferFile('docs/note.txt', "hello\n")],
                $senderKey,
                new TransferRecipient($recipient['fingerprint'], $recipient['public'], false),
            );
        }

        public function testPubkeyRoundTripAndThrowKeyidsAndTamperDetect(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $sender = TestKeyFactory::generate($gpg, 'sender2-xfer@example.invalid');
            $recipient = TestKeyFactory::generate($gpg, 'recip2-xfer@example.invalid');
            $cryptor = new GpgPackageCryptor($gpg);
            $settings = OpenPgpModuleSettings::fromArray([]);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $builder = new TransferPackageBuilder(
                $cryptor,
                $settings,
                new PasswordFallbackPassphraseFactory($settings, $catalog),
                gpgBinary: $gpg,
            );
            $reader = new TransferPackageReader($cryptor);
            $senderKey = new SigningKeyMaterial(
                $sender['fingerprint'],
                $sender['public'],
                $sender['secret'],
                $sender['passphrase'],
            );
            $recipientKey = new SigningKeyMaterial(
                $recipient['fingerprint'],
                $recipient['public'],
                $recipient['secret'],
                $recipient['passphrase'],
            );
            $payload = "patient-note-body-" . bin2hex(random_bytes(8));
            $built = $builder->buildForRecipient(
                [new TransferFile('docs/note.txt', $payload)],
                $senderKey,
                new TransferRecipient($recipient['fingerprint'], $recipient['public'], true),
            );
            $this->assertNull($built->passphrase);
            $this->assertMatchesRegularExpression('/^oe-transfer-[a-f0-9]{16}\.pgp$/', $built->filename);

            $packets = $cryptor->listPackets($built->ciphertext);
            $this->assertDoesNotMatchRegularExpression(
                '/keyid (?!0{16})[0-9A-F]{16}/i',
                $packets,
                'pubkey packet must not reveal recipient key IDs (--throw-keyids)',
            );

            $trusted = new InMemoryKeyRegistry();
            $trusted->add(new PublicKeyRecord($sender['fingerprint'], $sender['public']));
            $parsed = $reader->readWithRecipientSecret(
                $built->ciphertext,
                $recipientKey,
                $trusted,
            );
            $this->assertSame($payload, $parsed['files']['docs/note.txt']);

            $tampered = $built->ciphertext;
            $pos = strpos($tampered, '-----BEGIN');
            self::assertNotFalse($pos);
            // Flip a byte in the armor body.
            $bodyStart = strpos($tampered, "\n", $pos + 10);
            self::assertNotFalse($bodyStart);
            $chars = $tampered;
            $i = $bodyStart + 5;
            $chars[$i] = $chars[$i] === 'A' ? 'B' : 'A';
            $this->expectException(OpenPgpCryptoException::class);
            $reader->readWithRecipientSecret($chars, $recipientKey, $trusted);
        }

        public function testWrongSignerIsRejected(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $sender = TestKeyFactory::generate($gpg, 'good-signer@example.invalid');
            $other = TestKeyFactory::generate($gpg, 'other-signer@example.invalid');
            $recipient = TestKeyFactory::generate($gpg, 'recip-wrongsig@example.invalid');
            $cryptor = new GpgPackageCryptor($gpg);
            $settings = OpenPgpModuleSettings::fromArray([]);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $builder = new TransferPackageBuilder(
                $cryptor,
                $settings,
                new PasswordFallbackPassphraseFactory($settings, $catalog),
                gpgBinary: $gpg,
            );
            $built = $builder->buildForRecipient(
                [new TransferFile('docs/note.txt', "signed-by-sender\n")],
                new SigningKeyMaterial(
                    $sender['fingerprint'],
                    $sender['public'],
                    $sender['secret'],
                    $sender['passphrase'],
                ),
                new TransferRecipient($recipient['fingerprint'], $recipient['public'], true),
            );
            $wrongTrusted = new InMemoryKeyRegistry();
            $wrongTrusted->add(new PublicKeyRecord($other['fingerprint'], $other['public']));
            $reader = new TransferPackageReader($cryptor);
            $this->expectException(OpenPgpVerificationException::class);
            $reader->readWithRecipientSecret(
                $built->ciphertext,
                new SigningKeyMaterial(
                    $recipient['fingerprint'],
                    $recipient['public'],
                    $recipient['secret'],
                    $recipient['passphrase'],
                ),
                $wrongTrusted,
            );
        }

        public function testPasswordPackageOpensWithGeneratedPassphraseNotNearMiss(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            // Temporarily mark en-US reviewed with a tiny usable list via temp catalog dir.
            $tmp = sys_get_temp_dir() . '/openpgp-wl-' . bin2hex(random_bytes(4));
            mkdir($tmp, 0700);
            try {
                $words = [];
                for ($i = 0; $i < 5793; $i++) {
                    $words[] = 'w' . $i;
                }
                file_put_contents($tmp . '/en-US.txt', implode("\n", $words) . "\n");
                file_put_contents($tmp . '/en-US.status', "status: reviewed\n");

                $catalog = new PassphraseLanguageCatalog($tmp);
                $settings = OpenPgpModuleSettings::fromArray([
                    OpenPgpModuleSettings::PASSWORD_FALLBACK => '1',
                    OpenPgpModuleSettings::PASSPHRASE_LANGUAGE => 'en-US',
                ]);
                $this->assertTrue($settings->isPasswordFallbackEffectivelyEnabled($catalog));

                $sender = TestKeyFactory::generate($gpg, 'sender3-xfer@example.invalid');
                $cryptor = new GpgPackageCryptor($gpg);
                $builder = new TransferPackageBuilder(
                    $cryptor,
                    $settings,
                    new PasswordFallbackPassphraseFactory($settings, $catalog),
                    gpgBinary: $gpg,
                );
                $senderKey = new SigningKeyMaterial(
                    $sender['fingerprint'],
                    $sender['public'],
                    $sender['secret'],
                    $sender['passphrase'],
                );
                $payload = "secret-doc-" . bin2hex(random_bytes(4));
                $built = $builder->buildPasswordProtected(
                    [new TransferFile('docs/a.txt', $payload)],
                    $senderKey,
                    $gpg,
                );
                $this->assertNotNull($built->passphrase);
                $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+){3}$/', $built->passphrase);

                $trusted = new InMemoryKeyRegistry();
                $trusted->add(new PublicKeyRecord($sender['fingerprint'], $sender['public']));
                $reader = new TransferPackageReader($cryptor);
                $parsed = $reader->readWithPassphrase(
                    $built->ciphertext,
                    $built->passphrase,
                    $trusted,
                    true,
                );
                $this->assertSame($payload, $parsed['files']['docs/a.txt']);

                $near = Preg::replace('/^[^-]+/', 'zzzzzzzz', $built->passphrase);
                $this->assertNotSame($built->passphrase, $near);
                $this->expectException(OpenPgpCryptoException::class);
                $reader->readWithPassphrase($built->ciphertext, $near, $trusted, true);
            } finally {
                @unlink($tmp . '/en-US.txt');
                @unlink($tmp . '/en-US.status');
                @rmdir($tmp);
            }
        }
    }
}
