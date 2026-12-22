<?php

/**
 * Isolated ScheduleRangeQuery Test
 *
 * Reading a Total Schedule's dates and providers from the request: the default number of days
 * ending today, or from or to the one date given, when they're missing, providers in the order asked with no repeats, and refusing dates
 * that aren't real, providers that aren't positive IDs, a range that ends before it starts, and
 * one longer than allowed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use DateTimeImmutable;
use DomainException;
use OpenEMR\Appointment\Schedule\ScheduleRangeProblem;
use OpenEMR\Appointment\Schedule\ScheduleRangeQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class ScheduleRangeQueryTest extends TestCase
{
    /**
     * @param array<string, string|list<string>> $input
     */
    private static function parse(array $input, int $defaultDays = 7, int $maxDays = 31): ScheduleRangeQuery|ScheduleRangeProblem
    {
        return ScheduleRangeQuery::fromQuery(new InputBag($input), new DateTimeImmutable('2026-03-09 15:42'), $defaultDays, $maxDays);
    }

    public function testDatesAndProviders(): void
    {
        $query = self::parse(['from' => '2026-03-09', 'to' => '2026-03-15', 'provider' => ['8', '7', '8']]);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame('2026-03-09 00:00:00', $query->from->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-15 00:00:00', $query->to->format('Y-m-d H:i:s'));
        self::assertSame([8, 7], $query->providerIds);
        self::assertSame(7, $query->days());
    }

    public function testNothingAskedIsTheDefaultDaysEndingTodayAndEveryProvider(): void
    {
        $query = self::parse([], 7);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame('2026-03-03 00:00:00', $query->from->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-09 00:00:00', $query->to->format('Y-m-d H:i:s'));
        self::assertSame([], $query->providerIds);
    }

    public function testNoLastDateCoversTheDefaultDaysFromTheFirst(): void
    {
        $query = self::parse(['from' => '2026-02-26'], 5);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame('2026-03-02', $query->to->format('Y-m-d'));
    }

    public function testNoFirstDateCoversTheDefaultDaysUpToTheLast(): void
    {
        $query = self::parse(['to' => '2026-03-02'], 5);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame('2026-02-26', $query->from->format('Y-m-d'));
    }

    public function testTheDefaultIsNeverMoreThanTheMostAllowed(): void
    {
        $query = self::parse([], 60, 10);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame(10, $query->days());
    }

    public function testOneProviderWithoutBrackets(): void
    {
        $query = self::parse(['provider' => '7']);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame([7], $query->providerIds);
    }

    public function testExactlyTheMostDaysAllowed(): void
    {
        $query = self::parse(['from' => '2026-03-01', 'to' => '2026-03-31'], 7, 31);

        self::assertInstanceOf(ScheduleRangeQuery::class, $query);
        self::assertSame(31, $query->days());
    }

    /**
     * @param array<string, string|list<string>> $input
     */
    #[DataProvider('refusedProvider')]
    public function testRefused(array $input, ScheduleRangeProblem $problem): void
    {
        self::assertSame($problem, self::parse($input));
    }

    /**
     * @return array<string, array{array<string, string|list<string>>, ScheduleRangeProblem}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        return [
            'first date not a date' => [['from' => '03/09/2026'], ScheduleRangeProblem::NotUnderstood],
            'first date that does not exist' => [['from' => '2026-02-30'], ScheduleRangeProblem::NotUnderstood],
            'last date not a date with no first date' => [['to' => 'tomorrow'], ScheduleRangeProblem::NotUnderstood],
            'last date with a time' => [['from' => '2026-03-09', 'to' => '2026-03-10 08:00'], ScheduleRangeProblem::NotUnderstood],
            'first date as an array' => [['from' => ['2026-03-09']], ScheduleRangeProblem::NotUnderstood],
            'last date as an array' => [['to' => ['2026-03-09']], ScheduleRangeProblem::NotUnderstood],
            'first date with a NUL byte' => [['from' => "2026-03-09\0"], ScheduleRangeProblem::NotUnderstood],
            'provider zero' => [['provider' => ['7', '0']], ScheduleRangeProblem::NotUnderstood],
            'provider not a number' => [['provider' => ['7a']], ScheduleRangeProblem::NotUnderstood],
            'provider negative' => [['provider' => '-7'], ScheduleRangeProblem::NotUnderstood],
            'ends before it starts' => [['from' => '2026-03-09', 'to' => '2026-03-08'], ScheduleRangeProblem::EndsBeforeStart],
            'one day too many' => [['from' => '2026-03-01', 'to' => '2026-04-01'], ScheduleRangeProblem::TooLong],
        ];
    }

    public function testAtLeastOneDayMustBeAllowed(): void
    {
        $this->expectException(DomainException::class);
        self::parse([], 7, 0);
    }
}
