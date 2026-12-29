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
        $failure = new \RuntimeException('The audit database connection could not be opened');
        $committed = false;
        foreach ($this->buffer->pending() as $event) {
            if ($event->committedWrite) {
                $committed = true;
                break;
            }
        }
        $this->reportUnwrittenCommitted($failure);
        $this->buffer->drain();
        if ($committed) {
            throw $failure;
        }
    }

    public function reportUnwrittenCommitted(\Throwable $failure): void
    {
        $committed = [];
        $ordinary = [];
        foreach ($this->buffer->pending() as $event) {
            if ($event->committedWrite) {
                $committed[] = $event->committedContext();
                continue;
            }
            $ordinary[] = [
                'current_datetime' => $event->current_datetime,
                'event' => $event->event,
                'category' => $event->category,
                'success' => $event->success,
            ];
        }
        if ($committed === [] && $ordinary === []) {
            return;
        }
        $logger = $this->logger ?? ServiceContainer::getLogger();
        if ($committed !== []) {
            $logger->error('Committed audit events were not written', [
                'events' => $committed,
                'exceptionClass' => $failure::class,
            ]);
        }
        if ($ordinary !== []) {
            $logger->error('Audit events were not written', [
                'events' => $ordinary,
                'exceptionClass' => $failure::class,
            ]);
        }
    }
}
