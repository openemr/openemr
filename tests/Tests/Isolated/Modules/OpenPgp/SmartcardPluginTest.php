<?php

/**
 * Isolated tests for OpenPGP smart card login, lock, notes, audit chain, and WoT.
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
    use DateInterval;
    use DateTimeImmutable;
    use OpenEMR\Modules\OpenPgp\Audit\AuditChainService;
    use OpenEMR\Modules\OpenPgp\Audit\InMemoryAuditChainStore;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Key\InMemoryKeyRegistry;
    use OpenEMR\Modules\OpenPgp\Key\PublicKeyRecord;
    use OpenEMR\Modules\OpenPgp\Notes\GpgNoteEncryptor;
    use OpenEMR\Modules\OpenPgp\Notes\InMemorySensitiveNoteStore;
    use OpenEMR\Modules\OpenPgp\Notes\SensitiveNoteService;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Smartcard\CardLockService;
    use OpenEMR\Modules\OpenPgp\Smartcard\CardLoginFailure;
    use OpenEMR\Modules\OpenPgp\Smartcard\CardLoginService;
    use OpenEMR\Modules\OpenPgp\Smartcard\InMemoryChallengeStore;
    use OpenEMR\Modules\OpenPgp\Smartcard\InMemoryUserFingerprintLookup;
    use OpenEMR\Modules\OpenPgp\Smartcard\InMemoryUserSecurityStore;
    use OpenEMR\Modules\OpenPgp\Smartcard\MockCompanionVerifier;
    use OpenEMR\Modules\OpenPgp\Smartcard\SessionGate;
    use OpenEMR\Modules\OpenPgp\Smartcard\UserSecurityPreferences;
    use OpenEMR\Modules\OpenPgp\WebAuthn\InMemoryWebAuthnStore;
    use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnAssertionVerifier;
    use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnFailure;
    use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnRegistrationVerifier;
    use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnService;
    use OpenEMR\Modules\OpenPgp\Wot\CertificationRecord;
    use OpenEMR\Modules\OpenPgp\Wot\InMemoryWotStore;
    use OpenEMR\Modules\OpenPgp\Wot\TrustLevel;
    use OpenEMR\Modules\OpenPgp\Wot\TrustNetworkReport;
    use OpenEMR\Modules\OpenPgp\Wot\TrustPolicy;
    use OpenEMR\Modules\OpenPgp\Wot\WotAccessService;
    use OpenEMR\Modules\OpenPgp\Wot\WotPolicyEngine;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class SmartcardPluginTest extends TestCase
    {
        private const FP_USER = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        private const FP_OTHER = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
        private const FP_ANCHOR = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';
        private const FP_MID = 'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD';
        private const FP_HOP2 = 'EEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEE';

        public function testSettingsOffByDefault(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([]);
            $this->assertFalse($settings->isCardLoginEnabled());
            $this->assertFalse($settings->isWebAuthnEnabled());
            $this->assertFalse($settings->isCardLockEnabled());
            $this->assertFalse($settings->isSensitiveNotesEnabled());
            $this->assertFalse($settings->isSensitiveNotesEffectivelyEnabled());
            $this->assertFalse($settings->isAuditChainEnabled());
            $this->assertFalse($settings->isWotEnabled());
            $this->assertFalse($settings->anySmartcardFeatureEnabled());
        }

        public function testPasswordOnlyUserDoesNotRequireCardStep(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::CARD_LOGIN => '1',
            ]);
            $gate = new SessionGate($settings);
            $prefs = new UserSecurityPreferences(7, cardLoginEnabled: false);
            $this->assertFalse($gate->shouldRedirectToCardStep(true, $prefs, false, 'main.php'));

            $enabled = new UserSecurityPreferences(7, cardLoginEnabled: true);
            $this->assertTrue($gate->shouldRedirectToCardStep(true, $enabled, false, 'main.php'));

            $passwordOnly = $enabled->withPasswordOnly(true);
            $this->assertFalse($gate->shouldRedirectToCardStep(true, $passwordOnly, false, 'main.php'));
        }

        public function testCardPageCannotBeBypassedByAnotherUrl(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::CARD_LOGIN => '1',
            ]);
            $gate = new SessionGate($settings);
            $prefs = new UserSecurityPreferences(3, cardLoginEnabled: true);
            $this->assertTrue($gate->shouldRedirectToCardStep(true, $prefs, false, '/interface/patient_file/summary/demographics.php'));
            $this->assertFalse($gate->shouldRedirectToCardStep(true, $prefs, false, 'card-login.php'));
            $this->assertFalse($gate->shouldRedirectToCardStep(true, $prefs, true, 'demographics.php'));
        }

        public function testWrongKeyFailsCardLogin(): void
        {
            [$service, $lookup] = $this->cardService();
            $lookup->add(1, self::FP_USER);
            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $challenge = $service->issue(1, $now);
            $sig = MockCompanionVerifier::sign($challenge->payload, self::FP_OTHER);
            $result = $service->verify(1, $challenge->id, $sig, $now);
            $this->assertFalse($result->ok);
            $this->assertSame(CardLoginFailure::WrongKey, $result->failure);
        }

        public function testOldChallengeFailsCardLogin(): void
        {
            [$service, $lookup] = $this->cardService();
            $lookup->add(1, self::FP_USER);
            $issued = new DateTimeImmutable('2026-01-01 12:00:00');
            $challenge = $service->issue(1, $issued);
            $sig = MockCompanionVerifier::sign($challenge->payload, self::FP_USER);
            $later = $issued->add(new DateInterval('PT10M'));
            $result = $service->verify(1, $challenge->id, $sig, $later);
            $this->assertFalse($result->ok);
            $this->assertSame(CardLoginFailure::Expired, $result->failure);
        }

        public function testValidCardSignatureSucceeds(): void
        {
            [$service, $lookup] = $this->cardService();
            $lookup->add(1, self::FP_USER);
            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $challenge = $service->issue(1, $now);
            $sig = MockCompanionVerifier::sign($challenge->payload, self::FP_USER);
            $result = $service->verify(1, $challenge->id, $sig, $now);
            $this->assertTrue($result->ok);
            $this->assertSame(self::FP_USER, $result->fingerprint);
        }

        public function testWebAuthnValidAssertionWorksAndReplayFails(): void
        {
            $store = new InMemoryWebAuthnStore();
            $challenges = new InMemoryChallengeStore();
            $service = new WebAuthnService($challenges, $store, new WebAuthnAssertionVerifier(), 'localhost');
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $priv = '';
            $this->assertTrue(openssl_pkey_export($key, $priv));
            $this->assertIsString($priv);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            $pem = $details['key'] ?? '';
            $this->assertIsString($pem);
            $service->register(1, 'cred-1', $pem);

            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $challenge = $service->issue(1, $now);
            $assertion = $this->makeAssertion($priv, $challenge->payload, 1);
            $ok = $service->verifyAssertion(
            1,
            $challenge->id,
            'cred-1',
            $assertion['client'],
            $assertion['auth'],
            $assertion['sig'],
            $now,
            );
            $this->assertTrue($ok->ok);

            $replay = $service->verifyAssertion(
            1,
            $challenge->id,
            'cred-1',
            $assertion['client'],
            $assertion['auth'],
            $assertion['sig'],
            $now,
            );
            $this->assertFalse($replay->ok);
            $this->assertSame(WebAuthnFailure::Replay, $replay->failure);
        }

        public function testWebAuthnWrongUserKeyFails(): void
        {
            $store = new InMemoryWebAuthnStore();
            $service = new WebAuthnService(new InMemoryChallengeStore(), $store, new WebAuthnAssertionVerifier(), 'localhost');
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $priv = '';
            $this->assertTrue(openssl_pkey_export($key, $priv));
            $this->assertIsString($priv);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            $pem = is_string($details['key'] ?? null) ? $details['key'] : '';
            $service->register(1, 'cred-owner', $pem);

            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $challenge = $service->issue(2, $now);
            $assertion = $this->makeAssertion($priv, $challenge->payload, 1);
            $result = $service->verifyAssertion(
            2,
            $challenge->id,
            'cred-owner',
            $assertion['client'],
            $assertion['auth'],
            $assertion['sig'],
            $now,
            );
            $this->assertFalse($result->ok);
            $this->assertSame(WebAuthnFailure::WrongUser, $result->failure);
        }

        public function testLockOnRemovalAndMissingHeartbeatOnlyWhenOn(): void
        {
            $off = OpenPgpModuleSettings::fromArray([]);
            $on = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::CARD_LOCK => '1',
            OpenPgpModuleSettings::CARD_LOCK_HEARTBEAT => '30',
            ]);
            $users = new InMemoryUserSecurityStore();
            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $users->save(new UserSecurityPreferences(5, cardLockEnabled: true, lastHeartbeat: $now));

            $lockOff = new CardLockService($off, $users, new SessionGate($off));
            $this->assertFalse($lockOff->sessionMustEnd(5, $now->add(new DateInterval('PT120S'))));

            $lockOn = new CardLockService($on, $users, new SessionGate($on));
            $this->assertTrue($lockOn->heartbeat(5, $now, false) === false);
            $this->assertTrue($lockOn->sessionMustEnd(5, $now));

            $users->save(new UserSecurityPreferences(5, cardLockEnabled: true, lastHeartbeat: $now));
            $this->assertTrue($lockOn->sessionMustEnd(5, $now->add(new DateInterval('PT31S'))));
            $this->assertFalse($lockOn->sessionMustEnd(5, $now->add(new DateInterval('PT10S'))));
        }

        public function testSensitiveNotesRefusedWithoutEscrow(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::SENSITIVE_NOTES => '1',
            ]);
            $this->assertFalse($settings->canEnableSensitiveNotes());
            $service = new SensitiveNoteService(
            $settings,
            new InMemoryKeyRegistry(),
            new class implements \OpenEMR\Modules\OpenPgp\Notes\NoteEncryptorInterface {
                public function encryptTo(string $plaintext, array $recipientPublicKeysArmored): string
                {
                    return $plaintext;
                }
                public function decryptWithSecret(string $ciphertext, string $armoredSecret, string $passphrase): string
                {
                    return $ciphertext;
                }
            },
            new InMemorySensitiveNoteStore(),
            );
            $this->expectException(OpenPgpCryptoException::class);
            $service->create(9, 1, 'secret', self::FP_USER);
        }

        public function testEscrowDecryptsAndLostAuthorCardDoesNotLoseData(): void
        {
            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord(self::FP_USER, 'author-pub'));
            $registry->add(new PublicKeyRecord(self::FP_OTHER, 'escrow-pub'));
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::SENSITIVE_NOTES => '1',
            OpenPgpModuleSettings::ESCROW_KEY => self::FP_OTHER,
            ]);
            $encryptor = new class implements \OpenEMR\Modules\OpenPgp\Notes\NoteEncryptorInterface {
                public function encryptTo(string $plaintext, array $recipientPublicKeysArmored): string
                {
                    return \OpenEMR\Common\Utils\Json::encode(['p' => $plaintext, 'r' => $recipientPublicKeysArmored]);
                }

                public function decryptWithSecret(string $ciphertext, string $armoredSecret, string $passphrase): string
                {
                    $decoded = json_decode($ciphertext, true);
                    if (!is_array($decoded) || !isset($decoded['p'], $decoded['r']) || !is_array($decoded['r'])) {
                        throw new OpenPgpCryptoException('OpenPGP operation failed: mock decrypt');
                    }
                    if (!in_array($armoredSecret, $decoded['r'], true)) {
                        throw new OpenPgpCryptoException('OpenPGP operation failed: mock decrypt key');
                    }
                    return is_string($decoded['p']) ? $decoded['p'] : '';
                }
            };
            $store = new InMemorySensitiveNoteStore();
            $service = new SensitiveNoteService($settings, $registry, $encryptor, $store);
            $note = $service->create(4, 1, 'clinical secret', self::FP_USER);
            $this->assertSame('clinical secret', $encryptor->decryptWithSecret($note->ciphertext, 'escrow-pub', ''));
            $this->assertSame('clinical secret', $encryptor->decryptWithSecret($note->ciphertext, 'author-pub', ''));
        // Author card gone: escrow still decrypts the stored ciphertext.
            $this->assertSame('clinical secret', $encryptor->decryptWithSecret($note->ciphertext, 'escrow-pub', ''));
        }

        public function testEscrowDecryptsWithGpgWhenAvailable(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $author = TestKeyFactory::generate($gpg, 'author-note@example.invalid');
            $escrow = TestKeyFactory::generate($gpg, 'escrow-note@example.invalid');
            $registry = new InMemoryKeyRegistry();
            $registry->add(new PublicKeyRecord($author['fingerprint'], $author['public']));
            $registry->add(new PublicKeyRecord($escrow['fingerprint'], $escrow['public']));
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::SENSITIVE_NOTES => '1',
            OpenPgpModuleSettings::ESCROW_KEY => $escrow['fingerprint'],
            ]);
            $encryptor = new GpgNoteEncryptor($gpg);
            $store = new InMemorySensitiveNoteStore();
            $service = new SensitiveNoteService($settings, $registry, $encryptor, $store);
            $note = $service->create(4, 1, 'clinical secret', $author['fingerprint']);
            $plainEscrow = $encryptor->decryptWithSecret($note->ciphertext, $escrow['secret'], $escrow['passphrase']);
            $this->assertSame('clinical secret', $plainEscrow);
            $plainAuthor = $encryptor->decryptWithSecret($note->ciphertext, $author['secret'], $author['passphrase']);
            $this->assertSame('clinical secret', $plainAuthor);
            // Author card gone: escrow still decrypts the stored ciphertext.
            $again = $encryptor->decryptWithSecret($note->ciphertext, $escrow['secret'], $escrow['passphrase']);
            $this->assertSame('clinical secret', $again);
        }

        public function testAuditChainTamperBreaksChain(): void
        {
            $store = new InMemoryAuditChainStore();
            $chain = new AuditChainService($store);
            $chain->append('one');
            $chain->append('two');
            $this->assertTrue($chain->verify());
            $store->replacePayload(1, 'tampered');
            $this->assertFalse($chain->verify());
        }

        public function testWotPathLevelsHopLimitExpiryAndNotations(): void
        {
            $engine = new WotPolicyEngine();
            $now = new DateTimeImmutable('2026-06-01 00:00:00');
            $policy = new TrustPolicy(1, 3, true);
            $certs = [
            new CertificationRecord(self::FP_ANCHOR, self::FP_USER, ['role@openemr.org' => 'resident']),
            new CertificationRecord(self::FP_USER, self::FP_MID),
            new CertificationRecord(self::FP_MID, self::FP_HOP2),
            new CertificationRecord(self::FP_OTHER, self::FP_USER, ['role@openemr.org' => 'attending']),
            ];
            $anchors = [self::FP_ANCHOR];

            $anchorSigned = $engine->pathFor($anchors, $certs, [self::FP_USER], $policy, $now, 3);
            $this->assertSame(TrustLevel::AnchorSigned, $anchorSigned->level);
            $this->assertSame('resident', $anchorSigned->notations['role@openemr.org'] ?? null);

            $oneHop = $engine->pathFor($anchors, $certs, [self::FP_MID], $policy, $now, 3);
            $this->assertSame(TrustLevel::OneHop, $oneHop->level);

            $twoHops = $engine->pathFor($anchors, $certs, [self::FP_HOP2], $policy, $now, 3);
            $this->assertSame(TrustLevel::TwoHops, $twoHops->level);

            $limited = $engine->pathFor($anchors, $certs, [self::FP_HOP2], $policy, $now, 1);
            $this->assertSame(TrustLevel::Unknown, $limited->level);

            $expired = [
            new CertificationRecord(
                self::FP_ANCHOR,
                self::FP_USER,
                [],
                new DateTimeImmutable('2020-01-01 00:00:00'),
            ),
            ];
            $this->assertSame(
            TrustLevel::Unknown,
            $engine->pathFor($anchors, $expired, [self::FP_USER], $policy, $now, 3)->level,
            );

            $revoked = [
            new CertificationRecord(
                self::FP_ANCHOR,
                self::FP_USER,
                [],
                null,
                new DateTimeImmutable('2026-01-01 00:00:00'),
            ),
            ];
            $this->assertSame(
            TrustLevel::Unknown,
            $engine->pathFor($anchors, $revoked, [self::FP_USER], $policy, $now, 3)->level,
            );

            $nonAnchorOnly = [
            new CertificationRecord(self::FP_OTHER, self::FP_MID, ['role@openemr.org' => 'attending']),
            ];
            $ignored = $engine->pathFor($anchors, $nonAnchorOnly, [self::FP_MID], $policy, $now, 3);
            $this->assertArrayNotHasKey('role@openemr.org', $ignored->notations);
        }

        public function testWotNeverExceedsRbacAndLogsPathRevocationAndBreakGlass(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
            OpenPgpModuleSettings::WOT_ENABLED => '1',
            OpenPgpModuleSettings::WOT_MAX_HOPS => '3',
            ]);
            $store = new InMemoryWotStore(new TrustPolicy(1, 3, true));
            $store->addAnchor(self::FP_ANCHOR);
            $store->addCertification(new CertificationRecord(self::FP_ANCHOR, self::FP_USER));
            $lookup = new InMemoryUserFingerprintLookup();
            $lookup->add(11, self::FP_USER);
            $users = new InMemoryUserSecurityStore();
            $users->save(new UserSecurityPreferences(11));
            $service = new WotAccessService($settings, $store, new WotPolicyEngine(), $lookup, $users);
            $now = new DateTimeImmutable('2026-06-01 00:00:00');

            $deniedRole = $service->decide(11, 50, false, $now);
            $this->assertFalse($deniedRole->allowed);
            $this->assertSame(TrustLevel::RbacDenied, $deniedRole->level);

            $allowed = $service->decide(11, 50, true, $now);
            $this->assertTrue($allowed->allowed);
            $this->assertNotSame('', $allowed->trustPath);
            $this->assertNotSame([], $store->accessLog());
            $last = $store->accessLog()[array_key_last($store->accessLog())];
            $this->assertSame($allowed->trustPath, $last->decision->trustPath);

            $revokedPrefs = new UserSecurityPreferences(11, wotRevoked: true);
            $users->save($revokedPrefs);
            $revoked = $service->decide(11, 50, true, $now);
            $this->assertFalse($revoked->allowed);
            $this->assertSame(TrustLevel::Revoked, $revoked->level);

            $users->save(new UserSecurityPreferences(12));
            $lookup->add(12, self::FP_OTHER);
            $unknown = $service->decide(12, 50, true, $now);
            $this->assertFalse($unknown->allowed);

            $glass = $service->breakGlass(12, 77, 'emergency');
            $this->assertTrue($glass->allowed);
            $this->assertTrue($glass->breakGlass);
            $after = $service->decide(12, 77, true, $now, 'review');
            $this->assertTrue($after->allowed);
            $this->assertSame(TrustLevel::BreakGlass, $after->level);
        }

        public function testWebAuthnRegistrationExtractsPublicKey(): void
        {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            $this->assertIsArray($details['ec'] ?? null);
            $x = $details['ec']['x'] ?? '';
            $y = $details['ec']['y'] ?? '';
            $this->assertIsString($x);
            $this->assertIsString($y);
            $x = str_pad($x, 32, "\x00", STR_PAD_LEFT);
            $y = str_pad($y, 32, "\x00", STR_PAD_LEFT);

            $challenge = 'reg-challenge';
            $client = \OpenEMR\Common\Utils\Json::encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'https://localhost',
            ]);
            $credId = 'cred-bytes-123456';
            $cose = $this->cborHead(5, 5)
            . $this->cborValue(1) . $this->cborValue(2)
            . $this->cborValue(3) . $this->cborValue(-7)
            . $this->cborValue(-1) . $this->cborValue(1)
            . $this->cborValue(-2) . $this->cborBytes($x)
            . $this->cborValue(-3) . $this->cborBytes($y);
            $authData = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', 0)
            . str_repeat("\x00", 16)
            . pack('n', strlen($credId))
            . $credId
            . $cose;
            $attestation = $this->cborHead(5, 3)
            . $this->cborValue('fmt') . $this->cborValue('none')
            . $this->cborValue('attStmt') . $this->cborMap([])
            . $this->cborValue('authData') . $this->cborBytes($authData);
            $parsed = (new WebAuthnRegistrationVerifier())->verify($client, $attestation, $challenge, 'localhost');
            $this->assertSame(WebAuthnAssertionVerifier::base64UrlEncode($credId), $parsed['credentialId']);
            $this->assertStringContainsString('BEGIN PUBLIC KEY', $parsed['publicKeyPem']);

            $store = new InMemoryWebAuthnStore();
            $challenges = new InMemoryChallengeStore();
            $service = new WebAuthnService($challenges, $store, new WebAuthnAssertionVerifier(), 'localhost');
            $now = new DateTimeImmutable('2026-01-01 12:00:00');
            $issued = $service->issueRegistration(4, $now);
            $client2 = \OpenEMR\Common\Utils\Json::encode([
            'type' => 'webauthn.create',
            'challenge' => $issued->payload,
            'origin' => 'https://localhost',
            ]);
            $service->registerFromAttestation(4, $issued->id, $client2, $attestation, $now);
            $saved = $store->forUser(4);
            $this->assertCount(1, $saved);
        }

        public function testTrustNetworkReportListsStaleAndUnusual(): void
        {
            $now = new DateTimeImmutable('2026-06-01 00:00:00');
            $report = (new TrustNetworkReport())->build(
            [self::FP_ANCHOR],
            [
                new CertificationRecord(self::FP_ANCHOR, self::FP_USER),
                new CertificationRecord(
                    self::FP_OTHER,
                    self::FP_MID,
                    [],
                    new DateTimeImmutable('2020-01-01 00:00:00'),
                ),
            ],
            $now,
            );
            $this->assertNotSame([], $report['edges']);
            $this->assertSame('expired', $report['stale'][0]['reason'] ?? null);
            $this->assertNotSame([], $report['unusual']);
        }

        public function testWotDisabledLeavesAccessUnchanged(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([]);
            $service = new WotAccessService(
            $settings,
            new InMemoryWotStore(),
            new WotPolicyEngine(),
            new InMemoryUserFingerprintLookup(),
            new InMemoryUserSecurityStore(),
            );
            $decision = $service->decide(1, 2, true, new DateTimeImmutable('now'));
            $this->assertTrue($decision->allowed);
            $denied = $service->decide(1, 2, false, new DateTimeImmutable('now'));
            $this->assertFalse($denied->allowed);
        }

        /**
         * @return array{0: CardLoginService, 1: InMemoryUserFingerprintLookup}
         */
        private function cardService(): array
        {
            $lookup = new InMemoryUserFingerprintLookup();
            $service = new CardLoginService(
            new InMemoryChallengeStore(),
            new MockCompanionVerifier(),
            $lookup,
            );
            return [$service, $lookup];
        }

        /**
         * @return array{client: string, auth: string, sig: string}
         */
        private function makeAssertion(string $privatePem, string $challenge, int $signCount): array
        {
            $client = \OpenEMR\Common\Utils\Json::encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'https://localhost',
            ]);
            $auth = hash('sha256', 'localhost', true) . chr(0x01) . pack('N', $signCount);
            $signed = $auth . hash('sha256', $client, true);
            $sig = '';
            $this->assertTrue(openssl_sign($signed, $sig, $privatePem, OPENSSL_ALGO_SHA256));
            $this->assertIsString($sig);
            return ['client' => $client, 'auth' => $auth, 'sig' => $sig];
        }

        /**
         * @param array<int|string, mixed> $map
         */
        private function cborMap(array $map): string
        {
            $out = $this->cborHead(5, count($map));
            foreach ($map as $key => $value) {
                $out .= $this->cborValue($key);
                $out .= $this->cborValue($value);
            }
            return $out;
        }

        private function cborValue(mixed $value): string
        {
            if (is_int($value)) {
                if ($value >= 0) {
                    return $this->cborHead(0, $value);
                }
                return $this->cborHead(1, -1 - $value);
            }
            if (is_string($value)) {
                $major = Preg::match('/[^\x20-\x7e]/', $value) === 1 ? 2 : 3;
                if ($value === '' || Preg::match('/^[A-Za-z0-9._-]+$/', $value) === 1) {
                    $major = 3;
                }
                return $this->cborHead($major, strlen($value)) . $value;
            }
            if (is_array($value)) {
                return $this->cborMap($value);
            }
            $this->fail('unsupported cbor value');
        }

        private function cborBytes(string $value): string
        {
            return $this->cborHead(2, strlen($value)) . $value;
        }

        private function cborHead(int $major, int $length): string
        {
            if ($length < 24) {
                return chr(($major << 5) | $length);
            }
            if ($length < 256) {
                return chr(($major << 5) | 24) . chr($length);
            }
            return chr(($major << 5) | 25) . pack('n', $length);
        }
    }
}
