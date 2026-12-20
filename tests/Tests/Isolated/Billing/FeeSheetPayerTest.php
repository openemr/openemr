<?php

/**
 * Isolated tests for FeeSheetPayer::fromEffectiveInsurances(): the payer is the
 * company of the first (primary) row, and null for anything that isn't a whole
 * company id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetPayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FeeSheetPayerTest extends TestCase
{
    /**
     * @param list<array<mixed>> $rows
     */
    #[Test]
    #[DataProvider('cases')]
    public function takesThePayerOfThePrimaryRow(array $rows, ?string $expected): void
    {
        self::assertSame($expected, FeeSheetPayer::fromEffectiveInsurances($rows));
    }

    /**
     * @return array<string, array{list<array<mixed>>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cases(): array
    {
        return [
            'no policy in force' => [[], null],
            'primary company' => [[['type' => 'primary', 'provider' => '101']], '101'],
            'integer company' => [[['type' => 'primary', 'provider' => 101]], '101'],
            'only the primary counts' => [
                [['type' => 'primary', 'provider' => '101'], ['type' => 'secondary', 'provider' => '202']],
                '101',
            ],
            'blank company' => [[['type' => 'primary', 'provider' => '']], null],
            'zero company' => [[['type' => 'primary', 'provider' => '0']], null],
            'null company' => [[['type' => 'primary', 'provider' => null]], null],
            'missing company' => [[['type' => 'primary']], null],
            'company that is not a whole number' => [[['type' => 'primary', 'provider' => 'Acme']], null],
            'padded company' => [[['type' => 'primary', 'provider' => ' 101 ']], '101'],
        ];
    }
}
