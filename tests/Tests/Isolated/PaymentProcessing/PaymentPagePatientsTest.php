<?php

/**
 * A posted patient id is used only when it is a positive whole number.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PaymentProcessing;

use OpenEMR\PaymentProcessing\PaymentPagePatients;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentPagePatientsTest extends TestCase
{
    /**
     * @return array<string, array{mixed, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function postedPids(): array
    {
        return [
            'text' => ['5', 5],
            'int' => [12, 12],
            'zero' => ['0', null],
            'negative' => ['-5', null],
            'trailing text' => ['5abc', null],
            'decimal' => ['5.0', null],
            'empty' => ['', null],
            'missing' => [null, null],
            'list' => [['5'], null],
        ];
    }

    #[DataProvider('postedPids')]
    public function testOnlyAPositiveWholeNumberIsAPatientId(mixed $posted, ?int $expected): void
    {
        self::assertSame($expected, PaymentPagePatients::parse($posted));
    }
}
