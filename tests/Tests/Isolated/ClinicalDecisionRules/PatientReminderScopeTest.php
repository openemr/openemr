<?php

/**
 * Tests the patient scope parser for patient reminder updates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalDecisionRules;

use InvalidArgumentException;
use OpenEMR\ClinicalDecisionRules\PatientReminderScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PatientReminderScopeTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidPatientIdProvider(): array
    {
        return [
            'multiple patients' => ['1,2'],
            'non-numeric patient' => ['1 OR 1=1'],
            'zero' => [0],
            'string zero' => ['0'],
            'negative' => [-1],
            'overflow' => [PHP_INT_MAX . '0'],
            'request array' => [[5]],
            'boolean' => [true],
        ];
    }

    #[DataProvider('invalidPatientIdProvider')]
    public function testSinglePatientUpdatesRejectInvalidScope(mixed $patientId): void
    {
        $this->expectException(InvalidArgumentException::class);
        PatientReminderScope::parseLegacyPatientId($patientId);
    }

    /**
     * @return array<string, array{int|string|null, ?int}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function acceptedPatientIdProvider(): array
    {
        return [
            'integer' => [5, 5],
            'numeric string' => ['5', 5],
            'leading zeros' => ['005', 5],
            'blank clinic' => ['', null],
            'null clinic' => [null, null],
        ];
    }

    #[DataProvider('acceptedPatientIdProvider')]
    public function testSinglePatientScopeIsParsed(int|string|null $patientId, ?int $expected): void
    {
        self::assertSame($expected, PatientReminderScope::parseSinglePatientId($patientId));
        self::assertSame($expected, PatientReminderScope::parseLegacyPatientId($patientId));
    }

    public function testArrayKeysDoNotBecomeNamedSqlBindArguments(): void
    {
        $binds = [];
        array_push($binds, ...PatientReminderScope::patientIds(['first' => 1, 'second' => 2]));
        self::assertSame([1, 2], $binds);
    }
}
