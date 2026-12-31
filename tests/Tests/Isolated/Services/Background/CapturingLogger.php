<?php

/**
 * PSR-3 logger double that records warning calls for assertion.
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
use Psr\Log\LoggerInterface;

/**
 * PSR-3 logger double that records warning calls for assertion.
 */
class CapturingLogger extends AbstractLogger implements LoggerInterface
{
    /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
    public array $warnings = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // PSR-3 permits $level as any scalar; CapturingLogger only needs
        // to match the literal 'warning' level, so compare after a
        // string check rather than casting mixed.
        if (is_string($level) && $level === 'warning') {
            $this->warnings[] = ['level' => $level, 'message' => $message, 'context' => $context];
        }
    }
}
