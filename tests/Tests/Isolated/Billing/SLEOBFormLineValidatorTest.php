<?php

/**
 * Tests manual EOB form line parsing without a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\SLEOBFormLineValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SLEOBFormLineValidatorTest extends TestCase
{
    public function testParsesRenderedEobFormLines(): void
    {
        $lines = [
            '99213' => [
                'bal' => '125.00',
                'pay' => '100.00',
                'adj' => '25.00',
                'ins' => 'primary',
                'code_type' => 'CPT4',
                'reason' => 'CO-45',
            ],
        ];

        self::assertSame([
            '99213' => [
                'pay' => '100.00',
                'adj' => '25.00',
                'ins' => 'primary',
                'code_type' => 'CPT4',
                'reason' => 'CO-45',
            ],
        ], SLEOBFormLineValidator::parse($lines));
    }

    #[DataProvider('invalidEobLines')]
    public function testRejectsInvalidEobLines(mixed $formLines): void
    {
        $this->expectException(\UnexpectedValueException::class);
        SLEOBFormLineValidator::parse($formLines);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidEobLines(): array
    {
        $line = [
            'pay' => '100.00',
            'adj' => '25.00',
            'ins' => 'primary',
            'code_type' => 'CPT4',
            'reason' => 'CO-45',
        ];

        $cases = [
            'non-array input' => ['not-an-array'],
            'non-array line' => [['invalid-line']],
            'missing payment' => [['99213' => array_diff_key($line, ['pay' => true])]],
            'missing adjustment' => [['99213' => array_diff_key($line, ['adj' => true])]],
            'missing insurance' => [['99213' => array_diff_key($line, ['ins' => true])]],
            'missing code type' => [['99213' => array_diff_key($line, ['code_type' => true])]],
            'missing reason' => [['99213' => array_diff_key($line, ['reason' => true])]],
            'non-string required field' => [['99213' => array_replace($line, ['reason' => ['invalid']])]],
            'nonnumeric payment' => [['99213' => array_replace($line, ['pay' => 'invalid'])]],
            'nonnumeric adjustment' => [['99213' => array_replace($line, ['adj' => 'invalid'])]],
        ];

        return $cases;
    }
}
