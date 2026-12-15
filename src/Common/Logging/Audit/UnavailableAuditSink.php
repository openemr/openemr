<?php

/**
 * Holds audit events when the audit database cannot be opened.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\BC\ServiceContainer;
use Psr\Log\LoggerInterface;

final readonly class UnavailableAuditSink implements BatchSink
{
    public function __construct(
        private AuditEventBuffer $buffer = new AuditEventBuffer(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function record(Event $event): void
    {
        $this->buffer->add($event);
    }

    public function flush(): void
    {
        $this->reportUnwrittenCommitted(new \RuntimeException('The audit database connection could not be opened'));
        $this->buffer->drain();
    }

    public function reportUnwrittenCommitted(\Throwable $failure): void
    {
        $pending = [];
        foreach ($this->buffer->pending() as $event) {
            if (!$event->committedWrite) {
                continue;
            }
            $decoded = base64_decode($event->comments, true);
            $pending[] = [
                'event' => $event->event,
                'user' => $event->user,
                'patientId' => $event->patientId,
                'comment' => is_string($decoded) ? $decoded : $event->comments,
            ];
        }
        if ($pending === []) {
            return;
        }
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $logger->error('Committed audit events were not written', [
            'events' => $pending,
            'exception' => $failure,
        ]);
    }
}
