<?php

/**
 * Bare PECL \Exception must become OpenPgpCryptoException (fail-open catchable).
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

    use OpenEMR\Events\FailOpenEventDispatch;
    use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
    use OpenEMR\Modules\OpenPgp\Crypto\GnupgExtensionSigner;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\LoggerInterface;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    #[Group('isolated')]
    final class GnupgExceptionConversionTest extends TestCase
    {
        public function testBareExceptionFromGnupgIsConvertedToModuleRuntimeException(): void
        {
            $signer = new GnupgExtensionSigner(static function (): string {
                throw new \Exception('pecl gnupg boom');
            });

            // Bare \Exception must not escape: if conversion fails, PHPUnit reports an error.
            try {
                $signer->signDetached('payload', '-----BEGIN PGP PRIVATE KEY BLOCK-----\n...\n', 'secret');
                $this->fail('expected OpenPgpCryptoException');
            } catch (OpenPgpCryptoException $e) {
                // OpenPgpCryptoException extends RuntimeException (fail-open catchable).
                $previous = $e->getPrevious();
                $this->assertInstanceOf(\Exception::class, $previous);
                $this->assertSame('pecl gnupg boom', $previous->getMessage());
                $this->assertStringNotContainsString('secret', $e->getMessage());
            }
        }

        public function testConvertedExceptionIsCaughtByFailOpenDispatch(): void
        {
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(
                PatientDocumentCreatedEvent::EVENT_NAME,
                static function (): void {
                    $signer = new GnupgExtensionSigner(static function (): string {
                        throw new \Exception('pecl in listener');
                    });
                    $signer->signDetached('x', 'key', 'pass');
                },
            );

            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('error');

            $event = new PatientDocumentCreatedEvent(
                1,
                '00000000-0000-0000-0000-000000000001',
                1,
                'text/plain',
                hash('sha3-512', 'x'),
                static fn (): string => 'x',
            );

            $ok = FailOpenEventDispatch::dispatch(
                $dispatcher,
                $logger,
                $event,
                PatientDocumentCreatedEvent::EVENT_NAME,
            );
            $this->assertFalse($ok);
        }
    }
}
