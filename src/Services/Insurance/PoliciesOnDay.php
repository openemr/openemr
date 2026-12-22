<?php

/**
 * A patient's policies in force on a day, by level, for the screens that show them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Insurance;

use OpenEMR\Services\InsuranceService;

/**
 * The service's choice (EffectiveInsuranceRule), as the Billing Manager makes
 * it, with each level on its own: a current secondary shows after the primary
 * has ended. getEffectiveInsurances() stops at the first level with nothing in
 * force instead, because its callers read a row's position as its level.
 */
final readonly class PoliciesOnDay
{
    /**
     * @param array<string, EffectiveInsuranceRow> $byLevel keyed by InsuranceLevel value
     */
    private function __construct(private array $byLevel)
    {
    }

    /**
     * The policies in force on the day of $date. As with getEffectiveInsurances(),
     * a patient id or a date that can't be read gives no policies.
     *
     * @param mixed $pid  the patient's id: an int or a digit string
     * @param mixed $date Y-m-d or a DATETIME
     */
    public static function read(InsuranceService $service, mixed $pid, mixed $date): self
    {
        $id = EffectiveInsuranceRule::storedId($pid);
        $day = CoverageDay::fromStored($date);
        return self::of($id === null || $day === null ? [] : $service->getEffectiveInsuranceRows($id, $day));
    }

    /**
     * @param list<EffectiveInsuranceRow> $rows at most one per level
     */
    public static function of(array $rows): self
    {
        $byLevel = [];
        foreach ($rows as $row) {
            $byLevel[$row->policy->level->value] = $row;
        }
        return new self($byLevel);
    }

    public function has(InsuranceLevel $level): bool
    {
        return isset($this->byLevel[$level->value]);
    }

    /**
     * The company's name, or '' when no policy is in force at $level or its company has no name.
     */
    public function companyName(InsuranceLevel $level): string
    {
        return $this->byLevel[$level->value]->companyName ?? '';
    }

    /**
     * The insurance company's id, or null when no policy is in force at $level.
     */
    public function companyId(InsuranceLevel $level): ?int
    {
        return $this->byLevel[$level->value]->policy->companyId ?? null;
    }

    /**
     * A text column of the policy's insurance_data row (policy_number,
     * group_number, ...), or '' when no policy is in force at $level or the
     * column is blank.
     */
    public function column(InsuranceLevel $level, string $column): string
    {
        $value = $this->byLevel[$level->value]->columns[$column] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * The policy's insurance_data row with its company's name as provider_name,
     * as getInsuranceData() returns it, or [] when no policy is in force at $level.
     *
     * @return array<mixed>
     */
    public function row(InsuranceLevel $level): array
    {
        $policy = $this->byLevel[$level->value] ?? null;
        return $policy === null ? [] : $policy->columns + ['provider_name' => $policy->companyName];
    }
}
