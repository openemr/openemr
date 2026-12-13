<?php

/**
 * Isolated tests for parsing database identifiers used to resolve ERA claim identity.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EraPosting;

use OpenEMR\Billing\EraPosting\ClaimPosting;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ClaimPostingDatabaseIdTest extends TestCase
{
    public function testAcceptsPositiveIntegerIdsWithinRange(): void
    {
        $this->assertSame(1, $this->parse(1));
        $this->assertSame(123, $this->parse('000123'));
        $this->assertSame(PHP_INT_MAX, $this->parse((string) PHP_INT_MAX));
    }

    public function testRejectsMalformedNonPositiveAndOutOfRangeIds(): void
    {
        foreach ([null, false, 1.0, '', '0', '000', 0, -1, '-1', '+1', ' 1', '1 ', '1.0', '1e2', (string) PHP_INT_MAX . '0'] as $value) {
            $this->assertNull($this->parse($value));
        }
    }

    private function parse(mixed $value): ?int
    {
        $result = (new ReflectionMethod(ClaimPosting::class, 'positiveDatabaseId'))->invoke(null, $value);
        if ($result !== null && !is_int($result)) {
            throw new \UnexpectedValueException('Expected a positive integer or null.');
        }
        return $result;
    }
}
