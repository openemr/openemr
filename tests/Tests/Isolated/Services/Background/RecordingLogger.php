<?php

/**
 * Minimal PSR-3 logger that records every log call so tests can assert
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Background;

use Psr\Log\AbstractLogger;

/**
 * Minimal PSR-3 logger that records every log call so tests can assert
 * on level, message, and context without bringing in a Monolog handler.
 */
class RecordingLogger extends AbstractLogger
{
    // PSR-3 leaves the context array open: any keys, any values. Mirror
    // that here so PHPStan doesn't reject callers that pass mixed-keyed
    // context (which is legal under the interface even if our own call
    // sites use string keys).
    /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }
}
