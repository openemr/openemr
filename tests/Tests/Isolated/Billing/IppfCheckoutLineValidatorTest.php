<?php

/**
 * Tests IPPF checkout line parsing without a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\IppfCheckoutLineValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IppfCheckoutLineValidatorTest extends TestCase
{
    public function testParsesRenderedUnbilledAndBilledLines(): void
    {
        $lines = [
            [
                'code_type' => 'CPT4',
                'code' => '99213',
                'id' => '1',
                'amount' => '100.00',
                'billtime' => '',
                'tax' => ['1.00'],
                'chargecat' => 'clinic',
                'adjust' => '0.00',
                'memo' => '',
            ],
            [
                'code_type' => 'CPT4',
                'code' => '99214',
                'id' => '2',
                'amount' => '75.00',
                'billtime' => '2026-01-01 10:00:00',
            ],
        ];

        self::assertSame($lines, IppfCheckoutLineValidator::parse($lines, 1, true));
    }

    #[DataProvider('invalidCheckoutLines')]
    public function testRejectsInvalidCheckoutLines(mixed $lines, int $taxCount, bool $adjustmentsEnabled): void
    {
        $this->expectException(\UnexpectedValueException::class);
        IppfCheckoutLineValidator::parse($lines, $taxCount, $adjustmentsEnabled);
    }

    /**
     * @return array<string, array{mixed, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidCheckoutLines(): array
    {
        $line = [
            'code_type' => 'CPT4',
            'code' => '99213',
            'id' => '1',
            'amount' => '100.00',
            'billtime' => '',
            'tax' => ['1.00'],
            'chargecat' => 'clinic',
            'adjust' => '0.00',
            'memo' => '',
        ];

        return [
            'non-array input' => ['not-an-array', 0, false],
            'associative lines' => [['line' => $line], 0, false],
            'non-array line' => [['invalid-line'], 0, false],
            'missing code type' => [[array_diff_key($line, ['code_type' => true])], 0, false],
            'missing code' => [[array_diff_key($line, ['code' => true])], 0, false],
            'missing id' => [[array_diff_key($line, ['id' => true])], 0, false],
            'missing amount' => [[array_diff_key($line, ['amount' => true])], 0, false],
            'nonnumeric amount' => [[array_replace($line, ['amount' => 'invalid'])], 0, false],
            'non-string charge category' => [[array_replace($line, ['chargecat' => ['invalid']])], 0, false],
            'empty code type' => [[array_replace($line, ['code_type' => ''])], 0, false],
            'missing required taxes' => [[array_diff_key($line, ['tax' => true])], 1, false],
            'zero billing time is unbilled' => [[array_replace(array_diff_key($line, ['tax' => true]), ['billtime' => '0'])], 1, false],
            'taxes are not a list' => [[array_replace($line, ['tax' => ['rate' => '1.00']])], 1, false],
            'too few taxes' => [[array_replace($line, ['tax' => []])], 1, false],
            'nonnumeric tax' => [[array_replace($line, ['tax' => ['invalid']])], 1, false],
            'missing adjustment fields' => [[array_diff_key($line, ['adjust' => true, 'memo' => true])], 0, true],
            'nonnumeric adjustment' => [[array_replace($line, ['adjust' => 'invalid'])], 0, true],
            'non-string memo' => [[array_replace($line, ['memo' => ['invalid']])], 0, true],
            'non-string billing time' => [[array_replace($line, ['billtime' => ['invalid']])], 0, false],
        ];
    }
}
