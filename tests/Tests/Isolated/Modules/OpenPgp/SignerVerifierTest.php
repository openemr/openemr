<?php

/**
 * Sign/verify round-trips for gpg binary (and PECL when available).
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

    use DateTimeImmutable;
    use OpenEMR\Modules\OpenPgp\Crypto\GnupgExtensionSigner;
    use OpenEMR\Modules\OpenPgp\Crypto\GpgBinarySigner;
    use OpenEMR\Modules\OpenPgp\Crypto\GpgBinaryVerifier;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
    use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;
    use OpenEMR\Modules\OpenPgp\Key\InMemoryKeyRegistry;
    use OpenEMR\Modules\OpenPgp\Key\PublicKeyRecord;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class SignerVerifierTest extends TestCase
    {
        public function testGpgBinarySignAndVerifyRoundTrip(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $payload = "hello openpgp\nline2";

            $signer = new GpgBinarySigner($gpg);
            $sig = $signer->signDetached($payload, $key['secret'], $key['passphrase']);
            $this->assertStringContainsString('BEGIN PGP SIGNATURE', $sig);

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($key['fingerprint'], $key['public']));

            $verifier = new GpgBinaryVerifier($gpg);
            $verifier->verifyDetached($payload, $sig, $registry);
            $this->addToAssertionCount(1);
        }

        public function testVerifyRejectsTamperedPayload(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $signer = new GpgBinarySigner($gpg);
            $sig = $signer->signDetached('original', $key['secret'], $key['passphrase']);

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($key['fingerprint'], $key['public']));

            $this->expectException(OpenPgpVerificationException::class);
            (new GpgBinaryVerifier($gpg))->verifyDetached('tampered', $sig, $registry);
        }

        public function testVerifyRejectsUnknownKey(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $signerKey = TestKeyFactory::generate($gpg, 'signer@example.invalid');
            $otherKey = TestKeyFactory::generate($gpg, 'other@example.invalid');

            $sig = (new GpgBinarySigner($gpg))->signDetached('payload', $signerKey['secret'], $signerKey['passphrase']);

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($otherKey['fingerprint'], $otherKey['public']));

            try {
                (new GpgBinaryVerifier($gpg))->verifyDetached('payload', $sig, $registry);
                $this->fail('expected OpenPgpVerificationException');
            } catch (OpenPgpVerificationException $e) {
                $this->assertSame(VerificationFailureReason::UnknownKey, $e->reason);
            }
        }

        public function testVerifyRejectsRevokedKey(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $sig = (new GpgBinarySigner($gpg))->signDetached('payload', $key['secret'], $key['passphrase']);

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord(
                $key['fingerprint'],
                $key['public'],
                revokedAt: new DateTimeImmutable('2020-01-01'),
            ));

            try {
                (new GpgBinaryVerifier($gpg))->verifyDetached('payload', $sig, $registry);
                $this->fail('expected OpenPgpVerificationException');
            } catch (OpenPgpVerificationException $e) {
                $this->assertSame(VerificationFailureReason::RevokedKey, $e->reason);
            }
        }

        public function testVerifyRejectsExpiredKey(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $sig = (new GpgBinarySigner($gpg))->signDetached('payload', $key['secret'], $key['passphrase']);
            $now = new DateTimeImmutable('2026-01-15');

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord(
                $key['fingerprint'],
                $key['public'],
                expiresAt: new DateTimeImmutable('2026-01-01'),
            ));

            try {
                (new GpgBinaryVerifier($gpg, $now))->verifyDetached('payload', $sig, $registry);
                $this->fail('expected OpenPgpVerificationException');
            } catch (OpenPgpVerificationException $e) {
                $this->assertSame(VerificationFailureReason::ExpiredKey, $e->reason);
            }
        }

        public function testGpgProcessFailureBecomesModuleRuntimeException(): void
        {
            // Process failures must surface as OpenPgpCryptoException (RuntimeException subclass).
            $signer = new GpgBinarySigner('/nonexistent/gpg-binary-openpgp-test');
            try {
                $signer->signDetached('x', 'not-a-key', 'pass');
                $this->fail('expected OpenPgpCryptoException');
            } catch (OpenPgpCryptoException $e) {
                $this->assertStringStartsWith('OpenPGP operation failed:', $e->getMessage());
            }
        }

        public function testGnupgExtensionSignWhenAvailable(): void
        {
            if (!extension_loaded('gnupg')) {
                $this->markTestSkipped('PECL gnupg not loaded');
            }
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $payload = 'pecl round trip';

            $sig = (new GnupgExtensionSigner())->signDetached($payload, $key['secret'], $key['passphrase']);
            $this->assertStringContainsString('BEGIN PGP SIGNATURE', $sig);

            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($key['fingerprint'], $key['public']));
            (new GpgBinaryVerifier($gpg))->verifyDetached($payload, $sig, $registry);
            $this->addToAssertionCount(1);
        }

        public function testCrossBackendBinarySignPeclVerifyPathViaBinaryVerifier(): void
        {
            // PECL has no dedicated Verifier in Phase 4; cross-check is binary-signed
            // material verified by binary verifier (always), plus PECL sign when present.
            $gpg = TestKeyFactory::gpgOrSkip();
            $key = TestKeyFactory::generate($gpg);
            $payload = 'cross-backend';

            $sig = (new GpgBinarySigner($gpg))->signDetached($payload, $key['secret'], $key['passphrase']);
            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($key['fingerprint'], $key['public']));
            (new GpgBinaryVerifier($gpg))->verifyDetached($payload, $sig, $registry);

            if (extension_loaded('gnupg')) {
                $peclSig = (new GnupgExtensionSigner())->signDetached($payload, $key['secret'], $key['passphrase']);
                (new GpgBinaryVerifier($gpg))->verifyDetached($payload, $peclSig, $registry);
            }
            $this->addToAssertionCount(1);
        }
    }
}
