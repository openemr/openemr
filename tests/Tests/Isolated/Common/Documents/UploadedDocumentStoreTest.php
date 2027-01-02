<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Documents;

use OpenEMR\Common\Documents\UploadedDocumentStore;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class UploadedDocumentStoreTest extends TestCase
{
    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->remove('documentStoredRemotely');
    }

    #[Test]
    public function returnsTheIdOfAStoredFile(): void
    {
        $logger = self::recordingLogger();
        $store = new UploadedDocumentStore($logger, fn(): Document => $this->document('', '12'));

        self::assertSame(12, $this->storeOne($store));
        self::assertSame([12], $store->storedIds());
        self::assertFalse($store->hasFailure());
        self::assertSame([], $logger->reasons);
    }

    #[Test]
    #[DataProvider('failures')]
    public function logsAFailureWithoutThePath(string $error, string $reason): void
    {
        $logger = self::recordingLogger();
        $store = new UploadedDocumentStore($logger, fn(): Document => $this->document($error, null));

        self::assertNull($this->storeOne($store));
        self::assertSame([], $store->storedIds());
        self::assertTrue($store->hasFailure());
        self::assertSame([$reason], $logger->reasons);
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage starts.
     */
    public static function failures(): iterable
    {
        yield 'no path' => ['CouchDB save failed', 'CouchDB save failed'];
        yield 'path' => ['Failed to create /sites/default/documents/4217/abc', 'Failed to create'];
        yield 'path right after the message' => ['Failed to create/sites/default/documents/4217/abc', 'Failed to create'];
        yield 'Windows path' => ['Failed to create C:\\sites\\default\\documents\\4217\\abc', 'Failed to create'];
        yield 'no error and no ID' => ['', 'the saved document has no ID'];
    }

    #[Test]
    public function acceptsAFileSentToRemoteStorage(): void
    {
        $logger = self::recordingLogger();
        $store = new UploadedDocumentStore($logger, fn(): Document => $this->document('sent', null, 'remote-id'));

        self::assertNull($this->storeOne($store));
        self::assertSame([], $store->storedIds());
        self::assertFalse($store->hasFailure());
        self::assertSame([], $logger->reasons);
    }

    #[Test]
    public function reportsAFailureAfterAFileSentToRemoteStorage(): void
    {
        $documents = [$this->document('sent', null, true), $this->document('CouchDB save failed', null)];
        $store = new UploadedDocumentStore(self::recordingLogger(), static function () use (&$documents): Document {
            return array_shift($documents) ?? throw new \LogicException('Only two documents were expected');
        });

        $this->storeOne($store);
        self::assertFalse($store->hasFailure());
        $this->storeOne($store);
        self::assertTrue($store->hasFailure());
    }

    private function storeOne(UploadedDocumentStore $store): ?int
    {
        return $store->store('00', 3, 'ccda.xml', 'text/xml', '<ClinicalDocument/>');
    }

    /** A document whose save answers $error, after a listener marks it as stored remotely when $remoteMark is set. */
    private function document(string $error, ?string $id, mixed $remoteMark = null): Document
    {
        $document = $this->createStub(Document::class);
        $document->method('get_id')->willReturn($id);
        $document->method('createDocument')->willReturnCallback(static function () use ($error, $remoteMark): string {
            if ($remoteMark !== null) {
                OEGlobalsBag::getInstance()->set('documentStoredRemotely', $remoteMark);
            }
            return $error;
        });
        return $document;
    }

    /** @return AbstractLogger&object{reasons: list<mixed>} */
    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $reasons = [];

            /** @param array<mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->reasons[] = $context['reason'] ?? null;
            }
        };
    }
}
