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

final readonly class UnavailableAuditSink implements SinkInterface
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function record(Event $event): void
    {
        $failure = new \RuntimeException('The audit database connection could not be opened');
        LogTablesSink::reportUnwritten($event, $failure, $this->logger ?? ServiceContainer::getLogger());
        if ($event->committedWrite) {
            throw $failure;
        }
    }
}
