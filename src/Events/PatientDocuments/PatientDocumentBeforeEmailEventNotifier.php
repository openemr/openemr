<?php

/**
 * Fail-open dispatcher for PatientDocumentBeforeEmailEvent.
 *
 * On listener failure the original attachment bytes are kept and the send is
 * not cancelled by the error (existing email behaviour continues).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use OpenEMR\Events\FailOpenEventDispatch;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class PatientDocumentBeforeEmailEventNotifier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function notify(
        string $recipientEmail,
        int|string $documentId,
        string $attachmentContents,
        string $attachmentFilename,
        string $attachmentMimeType,
        string $body,
        string $patientName,
    ): PatientDocumentBeforeEmailEvent {
        $event = new PatientDocumentBeforeEmailEvent(
            $recipientEmail,
            $documentId,
            $attachmentContents,
            $attachmentFilename,
            $attachmentMimeType,
            $body,
            $patientName,
        );

        FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            $event,
            PatientDocumentBeforeEmailEvent::EVENT_NAME,
            ['document_id' => $documentId],
        );

        return $event;
    }
}
