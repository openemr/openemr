<?php

declare(strict_types=1);

/*
 * Tests for clinical rules patient birth dates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Isolated\ClinicalRules;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/library/classes/rulesets/library/RsPatient.php';

class RsPatientBirthDateTest extends TestCase
{
    public function testValidLeapDayIsPreserved(): void
    {
        $format = new \ReflectionMethod(\RsPatient::class, 'formatDateOfBirth');
        self::assertSame('2000-02-29 00:00:00', $format->invoke(null, '2000-02-29'));
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDatesAreRejected(mixed $dob): void
    {
        $format = new \ReflectionMethod(\RsPatient::class, 'formatDateOfBirth');
        $this->expectException(\UnexpectedValueException::class);
        $format->invoke(null, $dob);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidDates(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'zero date' => ['0000-00-00'],
            'zero year' => ['0000-01-01'],
            'invalid leap day' => ['2023-02-29'],
            'invalid month' => ['2020-13-01'],
            'unexpected format' => ['2020-1-01'],
            'non-string' => [123],
        ];
    }
}
