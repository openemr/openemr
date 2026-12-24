<?php

/**
 * Isolated Gad7Total Test
 *
 * Tests which stored values count toward the GAD-7 total.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Samuele Pittore
 * @copyright Copyright (c) 2026 Samuele Pittore
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\Gad7Total;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Gad7TotalTest extends TestCase
{
    /**
     * Same keys as Gad7Labels::$values, which cannot be built here because it calls xl().
     */
    private const SUPPORTED_SCORES = [0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three'];

    public function testStartsAtZero(): void
    {
        $this->assertSame(0, (new Gad7Total(self::SUPPORTED_SCORES))->value());
    }

    public function testAccumulatesSupportedScores(): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        foreach ([3, '2', 1, '0', '3'] as $score) {
            $total->add($score);
        }

        $this->assertSame(9, $total->value());
    }

    #[DataProvider('supportedScoreProvider')]
    public function testCountsSupportedScore(int|string $score, int $expected): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        $total->add($score);

        $this->assertSame($expected, $total->value());
    }

    /**
     * @return iterable<string, array{int|string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function supportedScoreProvider(): iterable
    {
        yield 'int 0' => [0, 0];
        yield 'int 1' => [1, 1];
        yield 'int 2' => [2, 2];
        yield 'int 3' => [3, 3];
        yield 'string 0' => ['0', 0];
        yield 'string 1' => ['1', 1];
        yield 'string 2' => ['2', 2];
        yield 'string 3' => ['3', 3];
    }

    #[DataProvider('unsupportedScoreProvider')]
    public function testIgnoresUnsupportedScore(mixed $score): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        $total->add(2);
        $total->add($score);

        $this->assertSame(2, $total->value());
    }

    public function testSupportedScoresLeaveNothingIgnored(): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        foreach ([0, '1', 2, '3'] as $score) {
            $total->add($score);
        }

        $this->assertFalse($total->hasIgnoredScore());
    }

    #[DataProvider('unsupportedScoreProvider')]
    public function testReportsIgnoredScore(mixed $score): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        $total->add($score);

        $this->assertTrue($total->hasIgnoredScore());
    }

    public function testIgnoredScoreStaysReportedAfterSupportedScores(): void
    {
        $total = new Gad7Total(self::SUPPORTED_SCORES);
        $total->add('01');
        $total->add('3');

        $this->assertTrue($total->hasIgnoredScore());
    }

    /**
     * @return iterable<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unsupportedScoreProvider(): iterable
    {
        yield 'exponent string' => ['1e30'];
        yield 'fraction string' => ['2.5'];
        yield 'negative string' => ['-5'];
        yield 'negative int' => [-5];
        yield 'above range int' => [4];
        yield 'above range string' => ['4'];
        yield 'leading zero' => ['01'];
        yield 'leading space' => [' 2'];
        yield 'trailing space' => ['2 '];
        yield 'decimal form' => ['1.0'];
        yield 'empty string' => [''];
        yield 'non-numeric string' => ['abc'];
        yield 'float' => [2.0];
        yield 'bool' => [true];
        yield 'null' => [null];
        yield 'array' => [[1]];
        yield 'unanswered placeholder' => ['undef'];
    }
}
