<?php

/**
 * Isolated Gad7Severity Test
 *
 * Tests the GAD-7 severity cut-points.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    jmanuellb <jmanuellb@users.noreply.github.com>
 * @copyright Copyright (c) 2026 jmanuellb
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\Gad7Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Gad7SeverityTest extends TestCase
{
    #[DataProvider('totalProvider')]
    public function testFromTotal(int $total, Gad7Severity $expected): void
    {
        $this->assertSame($expected, Gad7Severity::fromTotal($total));
    }

    /**
     * @return iterable<string, array{int, Gad7Severity}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function totalProvider(): iterable
    {
        yield 'lowest total' => [0, Gad7Severity::None];
        yield 'below mild' => [4, Gad7Severity::None];
        yield 'mild cut-point' => [5, Gad7Severity::Mild];
        yield 'below moderate' => [9, Gad7Severity::Mild];
        yield 'moderate cut-point' => [10, Gad7Severity::Moderate];
        yield 'below severe' => [14, Gad7Severity::Moderate];
        yield 'severe cut-point' => [15, Gad7Severity::Severe];
        yield 'highest total' => [21, Gad7Severity::Severe];
    }
}
