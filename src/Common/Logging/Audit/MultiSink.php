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
        if (!$event->committedWrite) {
            foreach ($this->sinks as $sink) {
                $sink->record($event);
            }

            return;
        }

        // Every sink gets a committed write before the failure is raised.
        $committedFailure = null;
        foreach ($this->sinks as $sink) {
            try {
                $sink->record($event);
            } catch (\RuntimeException $failure) {
                $committedFailure ??= $failure;
            }
        }
        if ($committedFailure !== null) {
            throw $committedFailure;
        }
    }
}
