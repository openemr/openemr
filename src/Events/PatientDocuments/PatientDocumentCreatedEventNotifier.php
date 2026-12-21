<?php

/**
 * Fail-open dispatcher for PatientDocumentCreatedEvent.
 *
 * A throwing listener is logged and swallowed so document storage still succeeds.
 * Nested createDocument() calls from a listener are skipped (re-entrancy guard)
 * so a signature-sidecar store cannot recurse forever.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Supermagnum
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use OpenEMR\Events\FailOpenEventDispatch;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PatientDocumentCreatedEventNotifier
{
    private static int $dispatchDepth = 0;

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param callable(): string $plaintextProvider
     */
    public function notify(
        int $documentId,
        string $uuid,
        int $pid,
        string $mimetype,
        string $hash,
        callable $plaintextProvider,
    ): void {
        if (self::$dispatchDepth > 0) {
            $this->logger->debug('Skipping nested patient.document.created dispatch', [
                'document_id' => $documentId,
                'depth' => self::$dispatchDepth,
            ]);
            return;
        }

        $event = new PatientDocumentCreatedEvent(
            $documentId,
            $uuid,
            $pid,
            $mimetype,
            $hash,
            $plaintextProvider instanceof \Closure
                ? $plaintextProvider
                : \Closure::fromCallable($plaintextProvider),
        );

        self::$dispatchDepth++;
        try {
            FailOpenEventDispatch::dispatch(
                $this->dispatcher,
                $this->logger,
                $event,
                PatientDocumentCreatedEvent::EVENT_NAME,
                ['document_id' => $documentId],
                // A document can still be created inside a caller's transaction: the C-CDA save
                // stores it and its ccda row together (EncounterccdadispatchTable::logCCDA()), so
                // its listeners are told before that commits, as they always have been.
                allowOpenTransaction: true,
            );
        } finally {
            self::$dispatchDepth--;
        }
    }
}
