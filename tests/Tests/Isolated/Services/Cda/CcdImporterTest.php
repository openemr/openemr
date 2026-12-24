<?php

/**
 * Tests which CCD documents the import refuses, and that a refused one is left where it was.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cda;

use OpenEMR\Services\Cda\CcdImporter;
use OpenEMR\Services\Cda\CcdImportStore;
use OpenEMR\Services\Cda\XmlExtended;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('isolated')]
final class CcdImporterTest extends TestCase
{
    private const CCD = '<ClinicalDocument><recordTarget><patientRole><id root="1"/></patientRole></recordTarget></ClinicalDocument>';

    /**
     * A readable CCD is moved into the CCD category and staged.
     */
    #[Test]
    public function importsReadableDocument(): void
    {
        $store = new FakeCcdImportStore(['doc7' => self::CCD]);

        self::assertTrue($this->importer($store)->import('doc7', moveToCcdCategory: true));
        self::assertSame(['doc7' => 'ccd'], $store->moved);
        self::assertSame(['doc7'], $store->stagedIds);
        self::assertSame(['patientRole' => ['id' => ['root' => '1']]], $store->staged['doc7']['recordTarget'] ?? null);
    }

    /**
     * An unreadable pending document is skipped and the next one still imports.
     */
    #[Test]
    public function skipsUnreadableDocumentAndImportsTheNext(): void
    {
        $store = new FakeCcdImportStore(['doc1' => '<ClinicalDocument><recordTarget>', 'doc2' => self::CCD]);

        self::assertSame(['doc1'], $this->importer($store)->importPending(['doc1', 'doc2']));
        self::assertSame(['doc2' => 'ccd'], $store->moved);
        self::assertSame(['doc2'], $store->stagedIds);
    }

    /**
     * A refused direct import reads nothing it shouldn't, and leaves the category unchanged.
     */
    #[Test]
    #[DataProvider('refusedDocumentProvider')]
    public function refusedDirectImportLeavesCategoryUnchanged(string $xml): void
    {
        $store = new FakeCcdImportStore(['doc7' => $xml]);

        self::assertFalse($this->importer($store)->import('doc7', moveToCcdCategory: true));
        self::assertSame([], $store->moved);
        self::assertSame([], $store->staged);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedDocumentProvider(): array
    {
        return [
            'not well formed' => ['<ClinicalDocument><recordTarget></ClinicalDocument>'],
            'uses XInclude' => [
                '<ClinicalDocument xmlns:xi="http://www.w3.org/2001/XInclude">'
                . '<recordTarget><xi:include href="patient.xml"/></recordTarget></ClinicalDocument>',
            ],
            'empty file' => [''],
            'not a CCD' => ['<note><to>x</to></note>'],
            'recordTarget with only text' => ['<ClinicalDocument><recordTarget>x</recordTarget></ClinicalDocument>'],
        ];
    }

    /**
     * A user without access to the CCD category is refused before the document is read.
     */
    #[Test]
    public function refusesUserWithoutCcdCategoryAccess(): void
    {
        $store = new FakeCcdImportStore(['doc7' => self::CCD], canAccess: false);

        self::assertFalse($this->importer($store)->import('doc7', moveToCcdCategory: true));
        self::assertSame([], $store->fetched);
        self::assertSame([], $store->moved);
        self::assertSame([], $store->staged);
    }

    /**
     * With no CCD category, the import is refused before the document is read.
     */
    #[Test]
    public function refusesWhenCcdCategoryIsMissing(): void
    {
        $store = new FakeCcdImportStore(['doc7' => self::CCD], category: null);

        self::assertNull($this->importer($store)->ccdCategoryId('doc7'));
        self::assertFalse($this->importer($store)->import('doc7'));
        self::assertSame([], $store->fetched);
        self::assertSame([], $store->staged);
    }

    /**
     * A blank ACL on the CCD category is passed to the ACL check as is, which allows everyone.
     */
    #[Test]
    public function passesCategoryAclToAccessCheck(): void
    {
        $store = new FakeCcdImportStore(['doc7' => self::CCD], category: ['id' => 'ccd', 'acoSpec' => '']);

        self::assertSame('ccd', $this->importer($store)->ccdCategoryId('doc7'));
        self::assertSame([''], $store->checkedAcl);
    }

    /**
     * Build an importer over the store, with CCD size limits on.
     */
    private function importer(FakeCcdImportStore $store): CcdImporter
    {
        return new CcdImporter($store, new XmlExtended(allowHugeDocuments: false), new NullLogger());
    }
}

/**
 * Holds documents in memory and records what the importer did with them.
 */
final class FakeCcdImportStore implements CcdImportStore
{
    /** @var list<string> */
    public array $fetched = [];

    /** @var array<string, string> document id => category id */
    public array $moved = [];

    /** @var array<string, array<string, mixed>> */
    public array $staged = [];

    /** @var list<string> */
    public array $stagedIds = [];

    /** @var list<string> */
    public array $checkedAcl = [];

    /**
     * @param array<string, string> $documents document id => stored XML
     * @param array{id: string, acoSpec: string}|null $category
     */
    public function __construct(
        private readonly array $documents,
        private readonly bool $canAccess = true,
        private readonly ?array $category = ['id' => 'ccd', 'acoSpec' => 'patients|docs'],
    ) {
    }

    /**
     * @return array{id: string, acoSpec: string}|null
     */
    public function ccdCategory(): ?array
    {
        return $this->category;
    }

    public function canAccess(string $acoSpec): bool
    {
        $this->checkedAcl[] = $acoSpec;
        return $this->canAccess;
    }

    public function fetchDocument(string $documentId): string
    {
        $this->fetched[] = $documentId;
        return $this->documents[$documentId];
    }

    public function moveToCategory(string $documentId, string $categoryId): void
    {
        $this->moved[$documentId] = $categoryId;
    }

    /**
     * @param array<string, mixed> $document
     */
    public function stage(array $document, string $documentId): void
    {
        $this->staged[$documentId] = $document;
        $this->stagedIds[] = $documentId;
    }
}
