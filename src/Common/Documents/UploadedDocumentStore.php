<?php

/**
 * Stores the documents of one upload request, and remembers whether any of them could not be stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Documents;

use Composer\Pcre\Preg;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use Psr\Log\LoggerInterface;

final class UploadedDocumentStore
{
    private const STORED_REMOTELY = 'documentStoredRemotely';

    /** @var list<int> */
    private array $storedIds = [];

    private bool $hasFailure = false;

    private readonly LoggerInterface $logger;

    /** @var \Closure(): Document */
    private readonly \Closure $newDocument;

    /**
     * @param (\Closure(): Document)|null $newDocument makes the document to save; defaults to a new Document
     */
    public function __construct(?LoggerInterface $logger = null, ?\Closure $newDocument = null)
    {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->newDocument = $newDocument ?? static fn(): Document => new Document();
    }

    /**
     * Stores one file.
     *
     * @return int|null the new document's ID; null when the file was not stored, or when a listener sent it to
     *                  remote storage, which leaves no local document
     */
    public function store(string $patientId, int $categoryId, string $name, string $mimeType, string $contents): ?int
    {
        // Listeners set this mark and nothing clears it, so one left by an earlier file would hide this file's failure.
        $globals = OEGlobalsBag::getInstance();
        $globals->remove(self::STORED_REMOTELY);

        $document = ($this->newDocument)();
        $error = $document->createDocument($patientId, $categoryId, $name, $mimeType, $contents);
        $id = $document->get_id();
        if ($error === '' && is_numeric($id)) {
            return $this->storedIds[] = (int) $id;
        }
        // createDocument() returns a message for remote storage too, which any true-like value marks.
        if (in_array($globals->get(self::STORED_REMOTELY), [null, false, 0, 0.0, '', '0', []], true)) {
            $this->reject($error === '' ? 'the saved document has no ID' : self::withoutPath($error));
        }
        return null;
    }

    /**
     * Records that a file was not stored. Leave its name out of the reason: it can identify a patient.
     */
    public function reject(string $reason): void
    {
        $this->hasFailure = true;
        $this->logger->error('Uploaded document not stored', ['reason' => $reason]);
    }

    /** Whether any file of this request was not stored. */
    public function hasFailure(): bool
    {
        return $this->hasFailure;
    }

    /**
     * The documents stored in this request.
     *
     * @return list<int>
     */
    public function storedIds(): array
    {
        return $this->storedIds;
    }

    /** Some of createDocument()'s messages end in the file's path, and its folder can be the patient's ID. */
    private static function withoutPath(string $error): string
    {
        return Preg::replace('~\s*(?:\b[A-Za-z]:)?[/\\\\].*~s', '', $error);
    }
}
