<?php

/**
 * A lab requisition that cannot be saved with its order is reported to the caller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use Document;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Documents\UploadedDocumentStore;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ProcedureOrder\RequisitionException;
use OpenEMR\Services\ProcedureOrder\RequisitionFiling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('isolated')]
final class RequisitionFilingIsolatedTest extends TestCase
{
    private mixed $previousAdodb;

    private mixed $previousLastError;

    public static function setUpBeforeClass(): void
    {
        // QueryUtils loads sql.inc.php on first use; keep it from connecting.
        if (!defined('OPENEMR_STATIC_ANALYSIS')) {
            require_once dirname(__DIR__, 5) . '/rector-bootstrap.php';
        }
    }

    protected function setUp(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $this->previousAdodb = $bag->get('adodb');
        $this->previousLastError = $bag->get('last_mysql_error');
        $bag->set('last_mysql_error', 'Table is read only');
    }

    protected function tearDown(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $bag->set('adodb', $this->previousAdodb);
        $bag->set('last_mysql_error', $this->previousLastError);
        $bag->remove('documentStoredRemotely');
    }

    /**
     * @param array<string, int> $categories
     */
    #[Test]
    #[DataProvider('categoryProvider')]
    public function theDocumentIsLinkedToTheOrder(array $categories, int $expectedCategory): void
    {
        $connection = $this->connect($categories);
        $document = $this->createMock(Document::class);
        $document->expects(self::once())->method('createDocument')
            ->with('5', $expectedCategory, 'ereq.pdf', 'application/pdf', '%PDF-')
            ->willReturn('');
        $document->method('get_id')->willReturn('12');

        $this->file($document);

        self::assertCount(1, $connection->updates);
        self::assertSame([7, 12], array_slice($connection->updates[0], 1), 'the order and the document');
    }

    /**
     * @return array<string, array{array<string, int>, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function categoryProvider(): array
    {
        return [
            'LabCorp category' => [['LabCorp' => 40, 'Lab Report' => 2], 40],
            'no LabCorp category' => [['Lab Report' => 2], 2],
            'neither category' => [[], 0],
        ];
    }

    #[Test]
    public function aDocumentThatWasNotStoredIsReported(): void
    {
        $connection = $this->connect(['Lab Report' => 2]);

        try {
            $this->file($this->document('CouchDB save failed', null));
            self::fail('The failure was not reported');
        } catch (RequisitionException $e) {
            self::assertStringNotContainsString('CouchDB', $e->getMessage());
        }
        self::assertSame([], $connection->updates);
    }

    #[Test]
    public function aDocumentThatWasNotLinkedIsReportedWithoutItsQuery(): void
    {
        $this->connect(['Lab Report' => 2], updatesSucceed: false);

        try {
            $this->file($this->document('', '12'));
            self::fail('The failure was not reported');
        } catch (RequisitionException $e) {
            self::assertStringNotContainsString('UPDATE', $e->getMessage());
            self::assertInstanceOf(SqlQueryException::class, $e->getPrevious());
        }
    }

    #[Test]
    public function aDocumentSentToRemoteStorageIsSaved(): void
    {
        $connection = $this->connect(['Lab Report' => 2]);
        $document = $this->createStub(Document::class);
        $document->method('get_id')->willReturn(null);
        $document->method('createDocument')->willReturnCallback(static function (): string {
            OEGlobalsBag::getInstance()->set('documentStoredRemotely', true);
            return 'Document was uploaded to remote storage';
        });

        $this->file($document);

        self::assertSame([], $connection->updates, 'there is no local document to link');
    }

    private function file(Document $document): void
    {
        $store = new UploadedDocumentStore(new NullLogger(), static fn(): Document => $document);
        (new RequisitionFiling($store))->file(5, 7, 'ereq.pdf', '%PDF-');
    }

    private function document(string $error, ?string $id): Document
    {
        $document = $this->createStub(Document::class);
        $document->method('createDocument')->willReturn($error);
        $document->method('get_id')->willReturn($id);
        return $document;
    }

    /**
     * @param array<string, int> $categories
     */
    private function connect(array $categories, bool $updatesSucceed = true): FakeRequisitionConnection
    {
        $connection = new FakeRequisitionConnection($categories, $updatesSucceed);
        OEGlobalsBag::getInstance()->set('adodb', ['db' => $connection]);
        return $connection;
    }
}

/**
 * Stands in for the ADOdb connection: it knows the document categories and records updates.
 */
final class FakeRequisitionConnection
{
    /** @var list<list<mixed>> the values bound to each update */
    public array $updates = [];

    /**
     * @param array<string, int> $categories
     */
    public function __construct(private readonly array $categories, private readonly bool $updatesSucceed)
    {
    }

    /**
     * @param list<mixed> $inputarr
     */
    public function Execute(string $sql, array $inputarr = []): FakeRequisitionRows|false
    {
        if (str_starts_with($sql, 'SELECT id FROM categories')) {
            $name = $inputarr[0] ?? null;
            $id = is_string($name) ? $this->categories[$name] ?? null : null;
            return new FakeRequisitionRows($id === null ? [] : [['id' => $id]]);
        }
        $this->updates[] = $inputarr;
        return $this->updatesSucceed ? new FakeRequisitionRows([]) : false;
    }
}

final class FakeRequisitionRows
{
    public bool $EOF = false;

    /**
     * @param list<array<string, int>> $rows
     */
    public function __construct(private array $rows)
    {
    }

    /**
     * @return array<string, int>|false
     */
    public function FetchRow(): array|false
    {
        $row = array_shift($this->rows);
        $this->EOF = $row === null;
        return $row ?? false;
    }
}
