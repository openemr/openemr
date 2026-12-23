<?php

/**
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

    use OpenEMR\Common\Database\SqlQueryException;
    use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
    use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
    use OpenEMR\Modules\OpenPgp\Key\InMemoryVerifiedRecipientResolver;
    use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
    use OpenEMR\Modules\OpenPgp\Key\SiteSigningKeyProviderInterface;
    use OpenEMR\Modules\OpenPgp\Key\VerifiedRecipientResolverInterface;
    use OpenEMR\Modules\OpenPgp\Listener\DocumentEmailEncryptListener;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Transfer\InMemoryTransferAuditRepository;
    use OpenEMR\Modules\OpenPgp\Transfer\PasswordFallbackPassphraseFactory;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\NullLogger;

    #[Group('isolated')]
    final class DocumentEmailEncryptListenerTest extends TestCase
    {
        private static function moduleRoot(): string
        {
            return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp';
        }

        private function siteKeys(SigningKeyMaterial $material): SiteSigningKeyProviderInterface
        {
            return new readonly class ($material) implements SiteSigningKeyProviderInterface {
                public function __construct(private SigningKeyMaterial $material)
                {
                }

                public function getSiteKey(): SigningKeyMaterial
                {
                    return $this->material;
                }
            };
        }

        private function unusedBuilder(): TransferPackageBuilder
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $settings = OpenPgpModuleSettings::fromArray([]);
            return new TransferPackageBuilder(
                new GpgPackageCryptor($gpg),
                $settings,
                new PasswordFallbackPassphraseFactory(
                    $settings,
                    PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot()),
                ),
                gpgBinary: $gpg,
            );
        }

        public function testEncryptOffLeavesAttachmentUnchanged(): void
        {
            $event = new PatientDocumentBeforeEmailEvent(
                'a@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $listener = new DocumentEmailEncryptListener(
                OpenPgpModuleSettings::fromArray([]),
                new InMemoryVerifiedRecipientResolver(),
                $this->siteKeys(new SigningKeyMaterial('F', 'p', 's', 'x')),
                $this->unusedBuilder(),
                new InMemoryTransferAuditRepository(),
                new NullLogger(),
                static fn(): int => 1,
                static fn(int|string $id): int => 9,
            );
            $listener($event);
            $this->assertSame('plain', $event->getAttachmentContents());
            $this->assertFalse($event->isCancelled());
            $this->assertSame([], $event->getWarnings());
        }

        public function testBlockPlainEmailCancelsWhenNoVerifiedKey(): void
        {
            $event = new PatientDocumentBeforeEmailEvent(
                'nobody@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $listener = new DocumentEmailEncryptListener(
                OpenPgpModuleSettings::fromArray([
                    OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                    OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => '1',
                ]),
                new InMemoryVerifiedRecipientResolver(),
                $this->siteKeys(new SigningKeyMaterial('F', 'p', 's', 'x')),
                $this->unusedBuilder(),
                new InMemoryTransferAuditRepository(),
                new NullLogger(),
                static fn(): int => 1,
                static fn(int|string $id): int => 9,
            );
            $listener($event);
            $this->assertTrue($event->isCancelled());
            $this->assertStringContainsString('blocked', strtolower($event->getCancelReason()));
        }

        public function testEncryptOnNoKeyWarnsAndSendsPlain(): void
        {
            $event = new PatientDocumentBeforeEmailEvent(
                'nobody@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $listener = new DocumentEmailEncryptListener(
                OpenPgpModuleSettings::fromArray([
                    OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                ]),
                new InMemoryVerifiedRecipientResolver(),
                $this->siteKeys(new SigningKeyMaterial('F', 'p', 's', 'x')),
                $this->unusedBuilder(),
                new InMemoryTransferAuditRepository(),
                new NullLogger(),
                static fn(): int => 1,
                static fn(int|string $id): int => 9,
            );
            $listener($event);
            $this->assertFalse($event->isCancelled());
            $this->assertSame('plain', $event->getAttachmentContents());
            $this->assertNotSame([], $event->getWarnings());
        }

        public function testSiteKeyDecryptFailureHonorsBlockPolicy(): void
        {
            $event = new PatientDocumentBeforeEmailEvent(
                'recip@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $recipients = new InMemoryVerifiedRecipientResolver();
            $recipients->add(
                'recip@example.com',
                new TransferRecipient('AA', 'PUB', true),
            );
            $throwingKeys = new class implements SiteSigningKeyProviderInterface {
                public function getSiteKey(): ?SigningKeyMaterial
                {
                    throw new \OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException(
                        'OpenPGP operation failed: decrypt signing key',
                    );
                }
            };
            $listener = new DocumentEmailEncryptListener(
                OpenPgpModuleSettings::fromArray([
                    OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                    OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => '1',
                ]),
                $recipients,
                $throwingKeys,
                $this->unusedBuilder(),
                new InMemoryTransferAuditRepository(),
                new NullLogger(),
                static fn(): int => 1,
                static fn(int|string $id): int => 9,
            );
            $listener($event);
            $this->assertTrue($event->isCancelled());
            $this->assertSame('plain', $event->getAttachmentContents());
        }

        public function testEncryptReplacesAttachmentAndWritesAudit(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $sender = TestKeyFactory::generate($gpg, 'site-email@example.invalid');
            $recip = TestKeyFactory::generate($gpg, 'recip-email@example.invalid');
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
            ]);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $builder = new TransferPackageBuilder(
                new GpgPackageCryptor($gpg),
                $settings,
                new PasswordFallbackPassphraseFactory($settings, $catalog),
                gpgBinary: $gpg,
            );
            $recipients = new InMemoryVerifiedRecipientResolver();
            $recipients->add(
                'recip-email@example.invalid',
                new TransferRecipient($recip['fingerprint'], $recip['public'], true),
            );
            $audit = new InMemoryTransferAuditRepository();
            $listener = new DocumentEmailEncryptListener(
                $settings,
                $recipients,
                $this->siteKeys(new SigningKeyMaterial(
                    $sender['fingerprint'],
                    $sender['public'],
                    $sender['secret'],
                    $sender['passphrase'],
                )),
                $builder,
                $audit,
                new NullLogger(),
                static fn(): int => 42,
                static fn(int|string $id): int => 99,
            );
            $event = new PatientDocumentBeforeEmailEvent(
                'recip-email@example.invalid',
                7,
                "doc-bytes\n",
                'note.txt',
                'text/plain',
                'note',
                'Pat',
            );
            $listener($event);
            $this->assertFalse($event->isCancelled());
            $this->assertNotSame("doc-bytes\n", $event->getAttachmentContents());
            $this->assertMatchesRegularExpression('/^oe-transfer-[a-f0-9]{16}\.pgp$/', $event->getAttachmentFilename());
            $this->assertSame('application/pgp-encrypted', $event->getAttachmentMimeType());
            $this->assertCount(1, $audit->all());
            $this->assertSame('export', $audit->all()[0]->direction);
            $this->assertSame('email', $audit->all()[0]->channel);
            $this->assertSame(99, $audit->all()[0]->pid);
            $this->assertSame(42, $audit->all()[0]->userId);
        }

        public function testRecipientLookupSqlFailureCancelsSend(): void
        {
            $event = new PatientDocumentBeforeEmailEvent(
                'recip@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $throwingRecipients = new class implements VerifiedRecipientResolverInterface {
                public function findVerifiedByEmail(string $email): ?\OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient
                {
                    throw new SqlQueryException('SELECT 1', 'lookup failed', sqlError: 'gone');
                }
            };
            $listener = new DocumentEmailEncryptListener(
                OpenPgpModuleSettings::fromArray([
                    OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                ]),
                $throwingRecipients,
                $this->siteKeys(new SigningKeyMaterial('F', 'p', 's', 'x')),
                $this->unusedBuilder(),
                new InMemoryTransferAuditRepository(),
                new NullLogger(),
                static fn(): int => 1,
                static fn(int|string $id): int => 9,
            );
            $listener($event);
            $this->assertTrue($event->isCancelled());
            $this->assertSame('plain', $event->getAttachmentContents());
        }
    }
}
