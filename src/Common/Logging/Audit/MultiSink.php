<?php

/**
 * Writes the audit event to multiple sinks
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

readonly class MultiSink implements SinkInterface
{
    /**
     * @param SinkInterface[] $sinks
     */
    public function __construct(
        private array $sinks,
    ) {
    }

    public function record(Event $event): void
    {
        $this->recordFrom($event, array_values($this->sinks), 0);
    }

    /**
     * @param list<SinkInterface> $sinks
     */
    private function recordFrom(Event $event, array $sinks, int $index): void
    {
        if (!isset($sinks[$index])) {
            return;
        }
        try {
            $sinks[$index]->record($event);
        } finally {
            $this->recordFrom($event, $sinks, $index + 1);
        }
    }
}
