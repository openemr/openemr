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

readonly class MultiSink implements BatchSink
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
        $committedFailure = null;
        foreach ($this->sinks as $sink) {
            if (!$sink instanceof BatchSink) {
                continue;
            }
            $sink->record($event);
            try {
                $sink->flush();
            } catch (\RuntimeException $failure) {
                $sink->reportUnwrittenCommitted($failure);
                if ($event->committedWrite) {
                    $committedFailure ??= $failure;
                }
            }
        }
        foreach ($this->sinks as $sink) {
            if ($sink instanceof BatchSink) {
                continue;
            }
            $sink->record($event);
        }
        if ($committedFailure !== null) {
            throw $committedFailure;
        }
    }

    public function flush(): void
    {
        foreach ($this->sinks as $sink) {
            if ($sink instanceof BatchSink) {
                $sink->flush();
            }
        }
    }

    /**
     * Forwards a failed flush to each sink.
     */
    public function reportUnwrittenCommitted(\Throwable $failure): void
    {
        foreach ($this->sinks as $sink) {
            if ($sink instanceof BatchSink) {
                $sink->reportUnwrittenCommitted($failure);
            }
        }
    }
}
