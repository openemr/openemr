<?php

/**
 * Which Total Schedule was asked for: a first and last date (from=Y-m-d, to=Y-m-d) and the
 * providers (provider[]=ID, repeated). With neither date the range is the default number of days
 * ending today; with one, the default number of days from or to it. No providers means every
 * provider the user may see.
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
     * @param int               $defaultDays how many days a range missing a date covers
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

        $span = new DateInterval('P' . ($defaultDays - 1) . 'D');
        // Read raw: ParameterBag::getString() throws on an array (from[]=...), which would be a 500.
        $fromText = $query->all()['from'] ?? '';
        $toText = $query->all()['to'] ?? '';
        if (!is_string($fromText) || !is_string($toText)) {
            return ScheduleRangeProblem::NotUnderstood;
        }
        $from = $fromText === '' ? null : self::date($fromText);
        $to = $toText === '' ? null : self::date($toText);
        if (($fromText !== '' && $from === null) || ($toText !== '' && $to === null)) {
            return ScheduleRangeProblem::NotUnderstood;
        }
        // Nothing asked: the default days ending today. One end asked: the default days from or to it.
        $to ??= $from === null ? $today->setTime(0, 0) : $from->add($span);
        $from ??= $to->sub($span);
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
        // createFromFormat() throws a ValueError on a NUL byte instead of returning false.
        if (str_contains($text, "\0")) {
            return null;
        }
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
