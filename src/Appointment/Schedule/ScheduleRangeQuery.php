<?php

/**
 * Which Total Schedule was asked for: a first and last date (from=Y-m-d, to=Y-m-d) and the
 * providers (provider[]=ID, repeated). A missing first date is today, a missing last date makes
 * the range the default number of days, and no providers means every provider the user may see.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateInterval;
use DateTimeImmutable;
use DomainException;
use Symfony\Component\HttpFoundation\ParameterBag;

final readonly class ScheduleRangeQuery
{
    /**
     * @param list<int> $providerIds in the order asked for, no repeats; empty for every provider
     */
    private function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public array $providerIds,
    ) {
    }

    /**
     * How many days the range covers, both ends counted.
     */
    public function days(): int
    {
        return self::daysBetween($this->from, $this->to);
    }

    /**
     * @param DateTimeImmutable $today  the user's date; its time is ignored
     * @param int               $defaultDays how many days a range without a last date covers
     * @param int               $maxDays the most days one page may cover
     */
    public static function fromQuery(
        ParameterBag $query,
        DateTimeImmutable $today,
        int $defaultDays,
        int $maxDays,
    ): self|ScheduleRangeProblem {
        if ($maxDays < 1) {
            throw new DomainException('A schedule must allow at least one day');
        }
        $defaultDays = max(1, min($defaultDays, $maxDays));

        $fromText = $query->getString('from');
        $from = $fromText === '' ? $today->setTime(0, 0) : self::date($fromText);
        if ($from === null) {
            return ScheduleRangeProblem::NotUnderstood;
        }
        $toText = $query->getString('to');
        $to = $toText === '' ? $from->add(new DateInterval('P' . ($defaultDays - 1) . 'D')) : self::date($toText);
        if ($to === null) {
            return ScheduleRangeProblem::NotUnderstood;
        }
        $providerIds = self::providerIds($query->all()['provider'] ?? []);
        if ($providerIds === null) {
            return ScheduleRangeProblem::NotUnderstood;
        }
        if ($to < $from) {
            return ScheduleRangeProblem::EndsBeforeStart;
        }
        if (self::daysBetween($from, $to) > $maxDays) {
            return ScheduleRangeProblem::TooLong;
        }
        return new self($from, $to, $providerIds);
    }

    private static function date(string $text): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        return $date === false || $date->format('Y-m-d') !== $text ? null : $date;
    }

    /**
     * @return list<int>|null null when any of them isn't a positive ID
     */
    private static function providerIds(mixed $value): ?array
    {
        $values = is_array($value) ? $value : [$value];
        $ids = [];
        foreach ($values as $one) {
            if (!is_string($one) || !ctype_digit($one) || (int) $one <= 0) {
                return null;
            }
            $ids[(int) $one] = (int) $one;
        }
        return array_values($ids);
    }

    private static function daysBetween(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return $from->diff($to)->days + 1;
    }
}
