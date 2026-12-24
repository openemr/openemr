<?php

/**
 * PoliciesOnDay: the policies in force on a day, by level, for the screens that show them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Insurance;

use OpenEMR\Services\Insurance\EffectiveInsurance;
use OpenEMR\Services\Insurance\EffectiveInsuranceRow;
use OpenEMR\Services\Insurance\InsuranceLevel;
use OpenEMR\Services\Insurance\PoliciesOnDay;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PoliciesOnDayTest extends TestCase
{
    private static function policy(InsuranceLevel $level, int $companyId, ?string $companyName, string $policyNumber): EffectiveInsuranceRow
    {
        return new EffectiveInsuranceRow(
            new EffectiveInsurance($level, $companyId, null, $companyId, null, null),
            $companyName,
            ['type' => $level->value, 'provider' => (string) $companyId, 'policy_number' => $policyNumber, 'copay' => null],
        );
    }

    /**
     * A current secondary still shows after the primary has ended, where getEffectiveInsurances() stops.
     */
    #[Test]
    public function eachLevelStandsOnItsOwn(): void
    {
        $policies = PoliciesOnDay::of([self::policy(InsuranceLevel::Secondary, 102, 'Second Payer', 'S-2')]);

        self::assertFalse($policies->has(InsuranceLevel::Primary));
        self::assertSame('', $policies->companyName(InsuranceLevel::Primary));
        self::assertNull($policies->companyId(InsuranceLevel::Primary));
        self::assertSame([], $policies->row(InsuranceLevel::Primary));
        self::assertTrue($policies->has(InsuranceLevel::Secondary));
        self::assertSame('Second Payer', $policies->companyName(InsuranceLevel::Secondary));
        self::assertSame(102, $policies->companyId(InsuranceLevel::Secondary));
        self::assertSame('S-2', $policies->column(InsuranceLevel::Secondary, 'policy_number'));
    }

    #[Test]
    public function aRowIsItsColumnsWithTheCompanyNameAsProviderName(): void
    {
        $policies = PoliciesOnDay::of([self::policy(InsuranceLevel::Primary, 101, 'First Payer', 'P-1')]);

        self::assertSame(
            ['type' => 'primary', 'provider' => '101', 'policy_number' => 'P-1', 'copay' => null, 'provider_name' => 'First Payer'],
            $policies->row(InsuranceLevel::Primary)
        );
    }

    #[Test]
    public function aCompanyWithNoNameAndABlankOrMissingColumnGiveEmptyText(): void
    {
        $policies = PoliciesOnDay::of([self::policy(InsuranceLevel::Primary, 101, null, 'P-1')]);

        self::assertSame('', $policies->companyName(InsuranceLevel::Primary));
        self::assertNull($policies->row(InsuranceLevel::Primary)['provider_name']);
        self::assertSame('', $policies->column(InsuranceLevel::Primary, 'copay'), 'NULL column');
        self::assertSame('', $policies->column(InsuranceLevel::Primary, 'no_such_column'));
    }
}
