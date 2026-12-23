<?php

/**
 * Database-backed coverage for OpenPGP registries, signatures, and smart-card stores.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $openPgpSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/src/';
    spl_autoload_register(static function (string $class) use ($openPgpSrc): void {
        $prefix = 'OpenEMR\\Modules\\OpenPgp\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $openPgpSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Services\Modules\OpenPgp {

    use DateInterval;
    use DateTimeImmutable;
    use OpenEMR\BC\ServiceContainer;
    use OpenEMR\Common\Database\QueryUtils;
    use OpenEMR\Modules\OpenPgp\Audit\DbAuditChainStore;
    use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Key\DbKeyRegistry;
    use OpenEMR\Modules\OpenPgp\Key\DbVerifiedRecipientResolver;
    use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
    use OpenEMR\Modules\OpenPgp\ModuleServices;
    use OpenEMR\Modules\OpenPgp\Notes\DbSensitiveNoteStore;
    use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Signature\DbSignatureRepository;
    use OpenEMR\Modules\OpenPgp\Signature\SignatureRecord;
    use OpenEMR\Modules\OpenPgp\Signature\SignatureTargetType;
    use OpenEMR\Modules\OpenPgp\Smartcard\DbChallengeStore;
    use OpenEMR\Modules\OpenPgp\Smartcard\DbUserFingerprintLookup;
    use OpenEMR\Modules\OpenPgp\Smartcard\DbUserSecurityStore;
    use OpenEMR\Modules\OpenPgp\Smartcard\LoginChallenge;
    use OpenEMR\Modules\OpenPgp\Smartcard\UserSecurityPreferences;
    use OpenEMR\Modules\OpenPgp\Transfer\DbTransferAuditRepository;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferAuditRecord;
    use OpenEMR\Modules\OpenPgp\WebAuthn\DbWebAuthnStore;
    use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnCredential;
    use OpenEMR\Modules\OpenPgp\Wot\AccessDecision;
    use OpenEMR\Modules\OpenPgp\Wot\CertificationRecord;
    use OpenEMR\Modules\OpenPgp\Wot\DbWotStore;
    use OpenEMR\Modules\OpenPgp\Wot\TrustLevel;
    use OpenEMR\Modules\OpenPgp\Wot\TrustPolicy;
    use PHPUnit\Framework\TestCase;

    final class OpenPgpDatabaseStoresTest extends TestCase
    {
        private const USER_ID = 98765021;
        private const OTHER_USER_ID = 98765022;
        private const PID = 98765021;
        private const FP_PUBLIC = 'A1B2C3D4E5F60718293A4B5C6D7E8F9012345678';
        private const FP_USER = 'B1B2C3D4E5F60718293A4B5C6D7E8F9012345678';
        private const FP_ANCHOR = 'C1B2C3D4E5F60718293A4B5C6D7E8F9012345678';
        private const FP_SIGNED = 'D1B2C3D4E5F60718293A4B5C6D7E8F9012345678';
        private const CHALLENGE = 'openpgp-db-store-challenge';
        private const CREDENTIAL = 'openpgp-db-store-credential';
        private const AUDIT_PAYLOAD = 'openpgp-db-store-audit';
        private const NOTE_CIPHER = 'openpgp-db-store-note';

        protected function setUp(): void
        {
            $this->ensureInstallTables();
            QueryUtils::clearSchemaCache();
            SmartcardSchema::ensure();
            $this->deleteFixtures();
        }

        protected function tearDown(): void
        {
            $this->deleteFixtures();
        }

        public function testKeyRegistryRoundTripAndOwnerGuards(): void
        {
            $registry = new DbKeyRegistry(ServiceContainer::getCrypto());
            $public = "-----BEGIN PGP PUBLIC KEY BLOCK-----\nfixture\n-----END PGP PUBLIC KEY BLOCK-----";
            $id = $registry->registerPublicKey(self::USER_ID, self::FP_PUBLIC, $public);
            $this->assertGreaterThan(0, $id);

            $found = $registry->findByFingerprint(strtolower(self::FP_PUBLIC));
            $this->assertNotNull($found);
            $this->assertSame(self::FP_PUBLIC, $found->fingerprint);
            $this->assertFalse($found->isRevoked());

            $suffix = $registry->findByFingerprint(substr(self::FP_PUBLIC, -16));
            $this->assertNotNull($suffix);
            $this->assertSame(self::FP_PUBLIC, $suffix->fingerprint);

            $this->assertTrue($registry->userHasRegisteredKey(self::USER_ID));
            $listed = false;
            foreach ($registry->listForAdmin() as $row) {
                if ($row['fingerprint'] === self::FP_PUBLIC) {
                    $listed = true;
                    $this->assertSame(self::USER_ID, $row['user_id']);
                    $this->assertFalse($row['has_secret']);
                }
            }
            $this->assertTrue($listed);

            $now = new DateTimeImmutable('2026-01-02 03:04:05');
            $registry->recordFingerprintVerification(self::FP_PUBLIC, self::USER_ID, 'in_person', $now);

            try {
                $registry->registerPublicKey(self::OTHER_USER_ID, self::FP_PUBLIC, $public);
                $this->fail('Owner change must be rejected');
            } catch (OpenPgpCryptoException $e) {
                $this->assertSame('OpenPGP operation failed: key owner mismatch', $e->getMessage());
            }

            $registry->revokeKey(self::FP_PUBLIC, $now);
            $registry->registerPublicKey(self::USER_ID, self::FP_PUBLIC, $public . "\n");
            $revoked = $registry->findByFingerprint(self::FP_PUBLIC);
            $this->assertNotNull($revoked);
            $this->assertTrue($revoked->isRevoked());

            $material = new SigningKeyMaterial(
                self::FP_USER,
                $public,
                'secret-fixture',
                'passphrase-fixture',
            );
            $registry->upsertUserKey(self::USER_ID, $material);
            $loaded = $registry->getUserKey(self::USER_ID);
            $this->assertNotNull($loaded);
            $this->assertSame(self::FP_USER, $loaded->fingerprint);
            $this->assertSame('secret-fixture', $loaded->armoredSecretKey);
            $this->assertSame('passphrase-fixture', $loaded->passphrase);

            $site = $registry->getSiteKey();
            $this->assertTrue($site === null || $site->fingerprint !== '');
            $this->assertNotSame([], $registry->all());
        }

        public function testSignatureAndTransferAuditStores(): void
        {
            $signatures = new DbSignatureRepository();
            $stored = $signatures->store(new SignatureRecord(
                SignatureTargetType::Document,
                self::PID,
                self::FP_PUBLIC,
                str_repeat('a', 128),
                'signature-fixture',
                '{"doc":1}',
            ));
            $this->assertNotNull($stored->id);
            $found = $signatures->findByTarget(SignatureTargetType::Document, self::PID);
            $this->assertCount(1, $found);
            $this->assertSame('signature-fixture', $found[0]->armoredSignature);
            $this->assertSame([], $signatures->findEsignSignatureIdsForTable(self::PID, 'forms'));

            $auditId = (new DbTransferAuditRepository())->record(new TransferAuditRecord(
                'export',
                'usb',
                self::PID,
                self::FP_PUBLIC,
                str_repeat('b', 128),
                '{"files":[]}',
                self::USER_ID,
            ));
            $this->assertGreaterThan(0, $auditId);

            $this->assertNull((new DbVerifiedRecipientResolver())->findVerifiedByEmail(''));
            $this->assertNull(
                (new DbVerifiedRecipientResolver())->findVerifiedByEmail('nobody-openpgp-db-store@example.invalid'),
            );
        }

        public function testSmartcardAndWotStores(): void
        {
            $security = new DbUserSecurityStore();
            $defaults = $security->get(self::USER_ID);
            $this->assertFalse($defaults->cardLoginEnabled);
            $security->save(new UserSecurityPreferences(
                self::USER_ID,
                cardLoginEnabled: true,
                webauthnEnabled: true,
                cardLockEnabled: true,
            ));
            $saved = $security->get(self::USER_ID);
            $this->assertTrue($saved->cardLoginEnabled);
            $this->assertTrue($saved->webauthnEnabled);
            $security->revokeWot(self::USER_ID, self::OTHER_USER_ID, new DateTimeImmutable('2026-01-03 00:00:00'));
            $this->assertTrue($security->get(self::USER_ID)->wotRevoked);

            $now = new DateTimeImmutable('2026-01-04 12:00:00');
            $challenges = new DbChallengeStore();
            $challenges->save(new LoginChallenge(
                self::CHALLENGE,
                self::USER_ID,
                'login',
                'payload-fixture',
                $now,
                $now->add(new DateInterval('PT5M')),
            ));
            $loaded = $challenges->find(self::CHALLENGE);
            $this->assertNotNull($loaded);
            $this->assertSame('payload-fixture', $loaded->payload);
            $challenges->markUsed(self::CHALLENGE, $now);
            $used = $challenges->find(self::CHALLENGE);
            $this->assertNotNull($used);
            $this->assertTrue($used->isUsed());
            $this->assertNull($challenges->find('missing-challenge'));

            $webauthn = new DbWebAuthnStore();
            $webauthn->save(new WebAuthnCredential(self::USER_ID, self::CREDENTIAL, 'pem-fixture', 1));
            $cred = $webauthn->findByCredentialId(self::CREDENTIAL);
            $this->assertNotNull($cred);
            $this->assertSame(1, $cred->signCount);
            $this->assertNotSame([], $webauthn->forUser(self::USER_ID));

            $notes = new DbSensitiveNoteStore();
            $note = $notes->insert(self::PID, self::USER_ID, self::NOTE_CIPHER);
            $this->assertSame(self::NOTE_CIPHER, $note->ciphertext);
            $this->assertNotSame([], $notes->forPatient(self::PID));

            $chain = new DbAuditChainStore();
            $entry = $chain->append(str_repeat('0', 128), self::AUDIT_PAYLOAD, str_repeat('1', 128));
            $this->assertSame(self::AUDIT_PAYLOAD, $entry->payload);
            $chain->replacePayload($entry->id, self::AUDIT_PAYLOAD . '-updated');
            $chain->attachSignature($entry->id, 'site-signature-fixture');
            $last = $chain->last();
            $this->assertNotNull($last);
            $this->assertNotSame([], $chain->all());

            $wot = new DbWotStore();
            $wot->addAnchor(self::FP_ANCHOR, 'fixture-anchor');
            $this->assertContains(self::FP_ANCHOR, $wot->anchors());
            $cert = new CertificationRecord(
                self::FP_ANCHOR,
                self::FP_SIGNED,
                ['role' => 'clinician'],
                $now->add(new DateInterval('P30D')),
            );
            $wot->addCertification($cert);
            $wot->storeVerifiedCertification($cert, 'armored-signature', 'armored-key');
            $this->assertNotSame([], $wot->certifications());
            $wot->savePolicy(new TrustPolicy(2, 3, false));
            $policy = $wot->policy();
            $this->assertSame(2, $policy->minSigners);
            $this->assertSame(3, $policy->maxHops);
            $this->assertFalse($policy->requireTwoHopVerification);
            $wot->grantPatient(self::USER_ID, self::PID, self::OTHER_USER_ID, 'fixture-grant', null);
            $this->assertTrue($wot->hasPatientGrant(self::USER_ID, self::PID, $now));
            $this->assertContains(self::PID, $wot->grantedPatientIds(self::USER_ID, $now));
            $wot->logAccess(self::USER_ID, self::PID, new AccessDecision(
                true,
                TrustLevel::OneHop,
                self::FP_ANCHOR,
                null,
                'fixture-access',
            ));
            $this->assertNotSame([], $wot->accessLog());
            $wot->recordBreakGlass(self::USER_ID, self::PID, 'fixture-break-glass');
            $this->assertTrue($wot->hasBreakGlass(self::USER_ID, self::PID));
            $this->assertContains(self::PID, $wot->breakGlassPatientIds(self::USER_ID));
            $this->assertNotSame([], $wot->flaggedBreakGlass());
            $wot->revokeCertification(self::FP_ANCHOR, self::FP_SIGNED, $now);

            $registry = new DbKeyRegistry(ServiceContainer::getCrypto());
            $registry->registerPublicKey(
                self::USER_ID,
                self::FP_PUBLIC,
                "-----BEGIN PGP PUBLIC KEY BLOCK-----\nfixture\n-----END PGP PUBLIC KEY BLOCK-----",
            );
            $fingerprints = (new DbUserFingerprintLookup())->fingerprintsForUser(self::USER_ID);
            $this->assertContains(self::FP_PUBLIC, $fingerprints);
        }

        public function testModuleServicesCreateWhenBackendAvailable(): void
        {
            $detector = new CryptoBackendDetector();
            if (!$detector->isAvailable()) {
                $this->markTestSkipped('No OpenPGP backend available');
            }
            $services = ModuleServices::create(
                $detector,
                OpenPgpModuleSettings::fromArray([]),
                ServiceContainer::getCrypto(),
            );
            $this->assertNull($services->keys->findByFingerprint('0000000000000000000000000000000000000000'));
            $this->assertFalse($services->keys->userHasRegisteredKey(self::OTHER_USER_ID));
        }

        private function ensureInstallTables(): void
        {
            $path = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/sql/install.sql';
            $sql = file_get_contents($path);
            $this->assertIsString($sql);
            if (str_starts_with($sql, "\xEF\xBB\xBF")) {
                $sql = substr($sql, 3);
            }
            $statement = '';
            $created = 0;
            foreach (explode("\n", $sql) as $line) {
                $trimmedLine = ltrim($line);
                if (str_starts_with($trimmedLine, '#') || str_starts_with($trimmedLine, '--')) {
                    continue;
                }
                $statement .= $line . "\n";
                if (!str_ends_with(rtrim($line), ';')) {
                    continue;
                }
                $trimmed = trim($statement);
                $statement = '';
                if (!str_starts_with($trimmed, 'CREATE TABLE IF NOT EXISTS')) {
                    continue;
                }
                QueryUtils::sqlStatementThrowException($trimmed);
                $created++;
            }
            $this->assertGreaterThan(0, $created);
        }

        private function deleteFixtures(): void
        {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_keys` WHERE `fingerprint` IN (?, ?)',
                [self::FP_PUBLIC, self::FP_USER],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_signatures` WHERE `target_id` = ?',
                [self::PID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_transfers` WHERE `pid` = ?',
                [self::PID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_user_security` WHERE `user_id` = ?',
                [self::USER_ID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_login_challenges` WHERE `challenge` = ?',
                [self::CHALLENGE],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_webauthn_credentials` WHERE `credential_id` = ?',
                [self::CREDENTIAL],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_sensitive_notes` WHERE `pid` = ?',
                [self::PID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_audit_chain` WHERE `payload` LIKE ?',
                [self::AUDIT_PAYLOAD . '%'],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_key_signatures` WHERE `signer_fingerprint` = ?',
                [self::FP_ANCHOR],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_trust_anchors` WHERE `fingerprint` = ?',
                [self::FP_ANCHOR],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_trust_policies` WHERE `min_signers` = ? AND `max_hops` = ?',
                [2, 3],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_wot_patient_grants` WHERE `user_id` = ? AND `pid` = ?',
                [self::USER_ID, self::PID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_wot_access_log` WHERE `user_id` = ? AND `pid` = ?',
                [self::USER_ID, self::PID],
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `openpgp_break_glass` WHERE `user_id` = ? AND `pid` = ?',
                [self::USER_ID, self::PID],
            );
        }
    }
}
