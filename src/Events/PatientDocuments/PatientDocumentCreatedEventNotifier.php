<?php

/**
 * Fail-open dispatcher for PatientDocumentCreatedEvent.
 *
 * A throwing listener is logged and swallowed so document storage still succeeds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Events\FailOpenEventDispatch;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class PatientDocumentCreatedEventNotifier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Narrow legacy Document::createDocument() fields and dispatch.
     *
     * @param callable(): string $plaintextProvider
     */
    public function notifyAfterPersist(
        mixed $documentId,
        mixed $uuidBytes,
        mixed $foreignId,
        mixed $fallbackPatientId,
        mixed $mimetype,
        mixed $hash,
        callable $plaintextProvider,
    ): void {
        if (!is_int($documentId) && !is_string($documentId)) {
            return;
        }

        $uuidString = '';
        if (is_string($uuidBytes)) {
            $uuidString = (strlen($uuidBytes) === 16)
                ? UuidRegistry::uuidToString($uuidBytes)
                : $uuidBytes;
        }

        $pid = (is_int($foreignId) || is_string($foreignId)) ? $foreignId : $fallbackPatientId;
        if (!is_int($pid) && !is_string($pid)) {
            return;
        }

        $this->notify(
            $documentId,
            $uuidString,
            $pid,
            is_string($mimetype) ? $mimetype : '',
            is_string($hash) ? $hash : '',
            $plaintextProvider,
        );
    }

    /**
     * @param callable(): string $plaintextProvider
     */
    public function notify(
        int|string $documentId,
        string $uuid,
        int|string $pid,
        string $mimetype,
        string $hash,
        callable $plaintextProvider,
    ): void {
        $event = new PatientDocumentCreatedEvent(
            $documentId,
            $uuid,
            $pid,
            $mimetype,
            $hash,
            $plaintextProvider,
        );

        FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            $event,
            PatientDocumentCreatedEvent::EVENT_NAME,
            ['document_id' => $documentId],
        );
    }
}
