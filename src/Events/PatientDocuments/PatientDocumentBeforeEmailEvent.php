<?php

/**
 * Fired before C_Document::document_send() so a listener can replace the
 * attachment bytes or cancel the send with a reason.
 *
 * With no listeners attached, the email is sent exactly as before.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use Symfony\Contracts\EventDispatcher\Event;

final class PatientDocumentBeforeEmailEvent extends Event
{
    public const EVENT_NAME = 'patient.document.before_email';

    private bool $cancelled = false;

    private string $cancelReason = '';

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly string $recipientEmail,
        private readonly int|string $documentId,
        private string $attachmentContents,
        private string $attachmentFilename,
        private string $attachmentMimeType,
        private readonly string $body,
        private readonly string $patientName,
    ) {
    }

    public function getRecipientEmail(): string
    {
        return $this->recipientEmail;
    }

    public function getDocumentId(): int|string
    {
        return $this->documentId;
    }

    public function getAttachmentContents(): string
    {
        return $this->attachmentContents;
    }

    public function getAttachmentFilename(): string
    {
        return $this->attachmentFilename;
    }

    public function getAttachmentMimeType(): string
    {
        return $this->attachmentMimeType;
    }

    public function replaceAttachment(string $contents, string $filename, string $mimeType): void
    {
        $this->attachmentContents = $contents;
        $this->attachmentFilename = $filename;
        $this->attachmentMimeType = $mimeType;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getPatientName(): string
    {
        return $this->patientName;
    }

    public function cancel(string $reason): void
    {
        $this->cancelled = true;
        $this->cancelReason = $reason;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function getCancelReason(): string
    {
        return $this->cancelReason;
    }

    public function addWarning(string $message): void
    {
        if ($message === '') {
            return;
        }
        $this->warnings[] = $message;
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }
}
