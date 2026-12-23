<?php

/**
 * Phase 5 document / e-sign signing behaviour (isolated, in-memory repos).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener {
    // Unqualified xl() in the listener resolves here during isolated tests,
    // even if another test already loaded the DB-backed translation layer.
    if (!function_exists('OpenEMR\Modules\OpenPgp\Listener\xl')) {
        function xl(string $constant): string
        {
            return $constant;
        }
    }
}

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Events\ESign\ESignSignedEvent;
    use OpenEMR\Events\FailOpenEventDispatch;
    use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
    use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
    use OpenEMR\Modules\OpenPgp\Crypto\SignerInterface;
    use OpenEMR\Modules\OpenPgp\Crypto\VerifierInterface;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
    use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
    use OpenEMR\Modules\OpenPgp\Key\SiteSigningKeyProviderInterface;
    use OpenEMR\Modules\OpenPgp\Key\UserSigningKeyProviderInterface;
    use OpenEMR\Modules\OpenPgp\Listener\DocumentCreatedListener;
    use OpenEMR\Modules\OpenPgp\Listener\DocumentIntegrityCheckListener;
    use OpenEMR\Modules\OpenPgp\Listener\EsignSignedListener;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use OpenEMR\Modules\OpenPgp\Signature\DocumentSigner;
    use OpenEMR\Modules\OpenPgp\Signature\EsignSigner;
    use OpenEMR\Modules\OpenPgp\Signature\InMemorySignatureRepository;
    use OpenEMR\Modules\OpenPgp\Signature\SignatureTargetType;
    use OpenEMR\Modules\OpenPgp\Signature\SignatureVerifierService;
    use OpenEMR\Modules\OpenPgp\Signature\VerificationStatus;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\LoggerInterface;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\HttpFoundation\Request;

    #[Group('isolated')]
    final class DocumentSignerListenerTest extends TestCase
    {
        public function testDocumentCreatedStoresSignatureWhenSiteKeyPresent(): void
        {
            $repo = new InMemorySignatureRepository();
            $signer = $this->successSigner('SIG');
            $site = $this->siteKey();
            $listener = new DocumentCreatedListener(new DocumentSigner($signer, $site, $repo));

            $event = new PatientDocumentCreatedEvent(
                42,
                '00000000-0000-0000-0000-000000000042',
                7,
                'text/plain',
                hash('sha3-512', 'body'),
                static fn (): string => 'body',
            );
            $listener($event);

            $rows = $repo->findByTarget(SignatureTargetType::Document, 42);
            $this->assertCount(1, $rows);
            $this->assertSame('SIG', $rows[0]->armoredSignature);
        }

        public function testDocumentCreatedWritesNothingWithoutSiteKey(): void
        {
            $repo = new InMemorySignatureRepository();
            $signer = $this->createMock(SignerInterface::class);
            $signer->expects($this->never())->method('signDetached');
            $site = new class implements SiteSigningKeyProviderInterface {
                public function getSiteKey(): ?SigningKeyMaterial
                {
                    return null;
                }
            };
            $listener = new DocumentCreatedListener(new DocumentSigner($signer, $site, $repo));
            $listener(new PatientDocumentCreatedEvent(
                1,
                '00000000-0000-0000-0000-000000000001',
                1,
                'text/plain',
                hash('sha3-512', 'x'),
                static fn (): string => 'x',
            ));
            $this->assertSame([], $repo->findByTarget(SignatureTargetType::Document, 1));
        }

        public function testSignerFailureIsCaughtByFailOpenDispatch(): void
        {
            $repo = new InMemorySignatureRepository();
            $signer = $this->createMock(SignerInterface::class);
            $signer->method('signDetached')->willThrowException(new OpenPgpCryptoException('sign boom'));
            $listener = new DocumentCreatedListener(new DocumentSigner($signer, $this->siteKey(), $repo));

            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(PatientDocumentCreatedEvent::EVENT_NAME, $listener);
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('error');

            $ok = FailOpenEventDispatch::dispatch(
                $dispatcher,
                $logger,
                new PatientDocumentCreatedEvent(
                    9,
                    '00000000-0000-0000-0000-000000000009',
                    1,
                    'text/plain',
                    hash('sha3-512', 'x'),
                    static fn (): string => 'x',
                ),
                PatientDocumentCreatedEvent::EVENT_NAME,
            );
            $this->assertFalse($ok);
            $this->assertSame([], $repo->findByTarget(SignatureTargetType::Document, 9));
        }

        public function testEsignCheckboxUntickedCreatesNoSignature(): void
        {
            $repo = new InMemorySignatureRepository();
            $signer = $this->createMock(SignerInterface::class);
            $signer->expects($this->never())->method('signDetached');
            $users = $this->userKeys(true);
            $request = Request::create('/', 'POST', []); // checkbox absent
            $listener = new EsignSignedListener(new EsignSigner($signer, $users, $repo), $users, $request);
            $event = new ESignSignedEvent(55, 1, 'form_encounter', 3, false, null, ['a' => 1]);
            $listener($event);
            $this->assertSame([], $repo->findByTarget(SignatureTargetType::Esign, 55));
            $this->assertSame([], $event->getWarnings());
        }

        public function testEsignUserWithoutKeyCreatesNoSignatureEvenIfChecked(): void
        {
            $repo = new InMemorySignatureRepository();
            $signer = $this->createMock(SignerInterface::class);
            $signer->expects($this->never())->method('signDetached');
            $users = $this->userKeys(false);
            $request = Request::create('/', 'POST', [EsignSignedListener::REQUEST_FIELD => '1']);
            $listener = new EsignSignedListener(new EsignSigner($signer, $users, $repo), $users, $request);
            $event = new ESignSignedEvent(55, 1, 'form_encounter', 3, false, null, ['a' => 1]);
            $listener($event);
            $this->assertSame([], $repo->findByTarget(SignatureTargetType::Esign, 55));
            $this->assertNotSame([], $event->getWarnings());
        }

        public function testUnsignedDocumentShowsNotSignedUnlessFailureSetting(): void
        {
            $repo = new InMemorySignatureRepository();
            $settings = OpenPgpModuleSettings::fromArray([]);
            $svc = new SignatureVerifierService(
                $repo,
                $this->createMock(VerifierInterface::class),
                $this->createMock(KeyRegistryInterface::class),
                $settings,
            );
            $this->assertSame(VerificationStatus::NotSigned, $svc->statusForDocument(1, 'x'));

            $strict = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::UNSIGNED_IS_FAILURE => '1',
            ]);
            $svc2 = new SignatureVerifierService(
                $repo,
                $this->createMock(VerifierInterface::class),
                $this->createMock(KeyRegistryInterface::class),
                $strict,
            );
            $this->assertSame(VerificationStatus::Failed, $svc2->statusForDocument(1, 'x'));
        }

        public function testIntegrityCheckAppendsNotSigned(): void
        {
            $repo = new InMemorySignatureRepository();
            $settings = OpenPgpModuleSettings::fromArray([]);
            $svc = new SignatureVerifierService(
                $repo,
                $this->createMock(VerifierInterface::class),
                $this->createMock(KeyRegistryInterface::class),
                $settings,
            );
            $listener = new DocumentIntegrityCheckListener($svc, static fn (int $id): string => 'plain');
            $event = new DocumentIntegrityCheckEvent(3, 1, 'h', 'h', true, 'hash ok');
            $listener($event);
            $this->assertStringContainsString('not signed', strtolower($event->getMessages()));
        }

        private function successSigner(string $sig): SignerInterface
        {
            $signer = $this->createMock(SignerInterface::class);
            $signer->method('signDetached')->willReturn($sig);
            return $signer;
        }

        private function siteKey(): SiteSigningKeyProviderInterface
        {
            return new FixedSiteKeyProvider(new SigningKeyMaterial('AA', 'PUB', 'SEC', 'pass'));
        }

        private function userKeys(bool $hasKey): UserSigningKeyProviderInterface
        {
            return new FixedUserKeyProvider(
                $hasKey ? new SigningKeyMaterial('BB', 'PUB', 'SEC', 'pass') : null,
            );
        }
    }

    final readonly class FixedSiteKeyProvider implements SiteSigningKeyProviderInterface
    {
        public function __construct(private ?SigningKeyMaterial $key)
        {
        }

        public function getSiteKey(): ?SigningKeyMaterial
        {
            return $this->key;
        }
    }

    final readonly class FixedUserKeyProvider implements UserSigningKeyProviderInterface
    {
        public function __construct(private ?SigningKeyMaterial $key)
        {
        }

        public function getUserKey(int $userId): ?SigningKeyMaterial
        {
            return $this->key;
        }

        public function userHasRegisteredKey(int $userId): bool
        {
            return $this->key !== null;
        }
    }
}
