<?php

/**
 * Fail-open dispatcher for DocumentIntegrityCheckEvent.
 *
 * Returns the (possibly listener-augmented) messages string. A throwing
 * listener is logged and the original messages are returned unchanged.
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

final readonly class DocumentIntegrityCheckEventNotifier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function notify(
        int|string $documentId,
        int|string|null $pid,
        string $storedHash,
        string $currentHash,
        bool $hashMatches,
        string $messages,
    ): string {
        $event = new DocumentIntegrityCheckEvent(
            $documentId,
            $pid,
            $storedHash,
            $currentHash,
            $hashMatches,
            $messages,
        );

        $ok = FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            $event,
            DocumentIntegrityCheckEvent::EVENT_NAME,
            ['document_id' => $documentId],
        );

        return $ok ? $event->getMessages() : $messages;
    }
}
