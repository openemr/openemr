<?php

/**
 * Isolated tests for ResultsPollLog: the HL7 results poller's batch log keeps out patient demographics.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use OpenEMR\Services\Procedure\ResultsPollLog;
use PHPUnit\Framework\TestCase;

final class ResultsPollLogTest extends TestCase
{
    public function testSummaryCountsMatchKeysWithoutWritingThem(): void
    {
        $key = '{"ss":"123-45-6789","fname":"Ann","lname":"Muñoz","DOB":"1970-01-02"}';
        $info = [
            'Lab/1/results.hl7' => ['mssgs' => ['*Segment 3 is misplaced or unknown']],
            'match' => [$key => true, '{"lname":"Smith"}' => true],
            'select' => [$key => '42'],
        ];

        $summary = ResultsPollLog::summarize($info);

        self::assertStringContainsString('Lab/1/results.hl7', $summary);
        self::assertStringContainsString('Segment 3 is misplaced or unknown', $summary);
        self::assertStringContainsString('Patient match requests: 2', $summary);
        self::assertStringContainsString('Patient match selections: 1', $summary);
        foreach (['123-45-6789', 'Ann', 'Muñoz', '1970-01-02', 'Smith'] as $identifier) {
            self::assertStringNotContainsString($identifier, $summary);
        }
    }

    public function testSummaryCountsZeroWhenThereAreNoMatches(): void
    {
        $summary = ResultsPollLog::summarize([]);

        self::assertStringContainsString('Patient match requests: 0', $summary);
        self::assertStringContainsString('Patient match selections: 0', $summary);
    }
}
