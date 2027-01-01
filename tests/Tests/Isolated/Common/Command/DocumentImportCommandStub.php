<?php

/**
 * Stub for DocumentImportCommand that replaces filesystem, DB, and
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\DocumentImportCommand;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Stub for DocumentImportCommand that replaces filesystem, DB, and
 * Document ORM calls with fixture data and call recorders.
 */
class DocumentImportCommandStub extends DocumentImportCommand
{
    /** @var list<array{name: string, mime: string, docPath: string, size: int, owner: int, pid: string}> */
    public array $addDocumentCalls = [];

    /** @var list<string> */
    public array $removedFiles = [];

    /** @var list<array{docPath: string, docUrl: string, mime: string, size: int, pid: string, owner: int}> */
    public array $persistInSituCalls = [];

    /** @var list<array{0: int, 1: int}> */
    public array $attachCalls = [];

    public int $lastResolvedCategoryId = 0;

    /**
     * @param list<array{pathname: string, filename: string, extension: string, size: int}> $files
     * @param array<string, mixed> $globalsOverrides
     * @param array{id: int, url: string}|null $persistResult
     * @param array<string, mixed>|null $addDocumentResult
     * @param list<list<array{id: int|string}>> $existingDocuments
     * @param array<string, int> $categoryByName
     */
    public function __construct(
        private readonly array $files = [],
        array $globalsOverrides = [],
        private readonly ?string $mimeOverride = 'application/octet-stream',
        private readonly ?array $persistResult = ['id' => 1, 'url' => 'file://fake'],
        private readonly ?array $addDocumentResult = ['url' => 'stored://fake'],
        private readonly bool $removeFileResult = true,
        private readonly array $existingDocuments = [],
        private readonly array $categoryByName = [],
    ) {
        parent::__construct();
        $this->setGlobalsBag(new OEGlobalsBag(array_replace([
            'scanner_output_directory' => '/tmp',
        ], $globalsOverrides)));
    }

    protected function loadHelpers(): void
    {
        // Skip legacy helper loading in tests.
    }

    protected function iterateDirectory(string $path): iterable
    {
        yield from $this->files;
    }

    protected function detectMimeType(string $path, string $extension): string
    {
        return $this->mimeOverride ?? parent::detectMimeType($path, $extension);
    }

    protected function resolveCategoryId(string $raw): int
    {
        $id = ctype_digit($raw) ? (int) $raw : $this->categoryByName[urldecode($raw)] ?? 1;
        $this->lastResolvedCategoryId = $id;
        return $id;
    }

    protected function findExistingDocument(string $docPath, string $docUrl): array
    {
        $this->existingQueue ??= $this->existingDocuments;
        return array_shift($this->existingQueue) ?? [];
    }

    /** @var list<list<array{id: int|string}>>|null */
    private ?array $existingQueue = null;

    protected function persistInSituDocument(
        string $docPath,
        string $docUrl,
        string $mime,
        int $size,
        string $pid,
        int $owner,
    ): ?array {
        $this->persistInSituCalls[] = [
            'docPath' => $docPath,
            'docUrl' => $docUrl,
            'mime' => $mime,
            'size' => $size,
            'pid' => $pid,
            'owner' => $owner,
        ];
        return $this->persistResult;
    }

    protected function attachToCategory(int $categoryId, int $documentId): void
    {
        $this->attachCalls[] = [$categoryId, $documentId];
    }

    protected function addDocument(
        string $name,
        string $mime,
        string $docPath,
        int $size,
        int $owner,
        string $pid,
    ): ?array {
        $this->addDocumentCalls[] = [
            'name' => $name,
            'mime' => $mime,
            'docPath' => $docPath,
            'size' => $size,
            'owner' => $owner,
            'pid' => $pid,
        ];
        return $this->addDocumentResult;
    }

    protected function removeFile(string $path): bool
    {
        $this->removedFiles[] = $path;
        return $this->removeFileResult;
    }
}
