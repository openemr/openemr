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

    use OpenEMR\Modules\OpenPgp\Crypto\GpgPackageCryptor;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Key\InMemoryKeyRegistry;
    use OpenEMR\Modules\OpenPgp\Key\PublicKeyRecord;
    use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Transfer\InMemoryTransferAuditRepository;
    use OpenEMR\Modules\OpenPgp\Transfer\PasswordFallbackPassphraseFactory;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferFile;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferImportService;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageBuilder;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferPackageReader;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class TransferImportAuditTest extends TestCase
    {
        private static function moduleRoot(): string
        {
            return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp';
        }

        public function testImportRequiresManualPatientId(): void
        {
            $audit = new InMemoryTransferAuditRepository();
            $importer = new TransferImportService(
                new TransferPackageReader(new GpgPackageCryptor(TestKeyFactory::gpgOrSkip())),
                $audit,
                new InMemoryKeyRegistry(),
            );
            $preview = \OpenEMR\Modules\OpenPgp\Transfer\TransferImportPreview::fromParsed(
                \OpenEMR\Modules\OpenPgp\Transfer\TransferManifest::fromFiles([
                    new TransferFile('docs/a.txt', 'x'),
                ]),
                ['docs/a.txt' => 'x'],
                hash('sha3-512', 'pkg'),
            );
            $this->expectException(OpenPgpCryptoException::class);
            $importer->recordImportAudit($preview, 0, 1, null);
        }

        public function testImportAuditDoesNotInferPatientFromPackage(): void
        {
            $gpg = TestKeyFactory::gpgOrSkip();
            $sender = TestKeyFactory::generate($gpg, 'imp-sender@example.invalid');
            $recip = TestKeyFactory::generate($gpg, 'imp-recip@example.invalid');
            $settings = OpenPgpModuleSettings::fromArray([]);
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $cryptor = new GpgPackageCryptor($gpg);
            $builder = new TransferPackageBuilder(
                $cryptor,
                $settings,
                new PasswordFallbackPassphraseFactory($settings, $catalog),
                gpgBinary: $gpg,
            );
            $built = $builder->buildForRecipient(
                [new TransferFile('docs/note.txt', "hello-import\n")],
                new SigningKeyMaterial(
                    $sender['fingerprint'],
                    $sender['public'],
                    $sender['secret'],
                    $sender['passphrase'],
                ),
                new TransferRecipient($recip['fingerprint'], $recip['public'], true),
            );
            $trusted = new InMemoryKeyRegistry();
            $trusted->add(new PublicKeyRecord($sender['fingerprint'], $sender['public']));
            $audit = new InMemoryTransferAuditRepository();
            $importer = new TransferImportService(
                new TransferPackageReader($cryptor),
                $audit,
                $trusted,
            );
            $preview = $importer->previewWithSecret(
                $built->ciphertext,
                new SigningKeyMaterial(
                    $recip['fingerprint'],
                    $recip['public'],
                    $recip['secret'],
                    $recip['passphrase'],
                ),
            );
            $this->assertSame("hello-import\n", $preview->files['docs/note.txt']);
            $this->assertSame($sender['fingerprint'], $preview->signerFingerprint);
            // Operator chooses pid 777 by hand — nothing in the package implies a patient.
            $importer->recordImportAudit($preview, 777, 5, $sender['fingerprint']);
            $this->assertCount(1, $audit->all());
            $this->assertSame('import', $audit->all()[0]->direction);
            $this->assertSame(777, $audit->all()[0]->pid);
            $this->assertSame(5, $audit->all()[0]->userId);
        }
    }
}
