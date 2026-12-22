<?php

/**
 * Isolated ScheduleQuery Test
 *
 * Reading the provider and date of a daily schedule from the request, and refusing anything
 * that isn't a positive ID and a real Y-m-d date.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use OpenEMR\Appointment\Schedule\ScheduleQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ScheduleQueryTest extends TestCase
{
    public function testAProviderAndADate(): void
    {
        $query = ScheduleQuery::fromQuery((new Request(['provider' => '7', 'date' => '2026-03-09']))->query);

        self::assertNotNull($query);
        self::assertSame(7, $query->providerId);
        self::assertSame('2026-03-09 00:00:00', $query->date->format('Y-m-d H:i:s'));
    }

    /**
     * @param array<string, string|list<string>> $input
     */
    #[DataProvider('refusedProvider')]
    public function testRefused(array $input): void
    {
        self::assertNull(ScheduleQuery::fromQuery((new Request($input))->query));
    }

    /**
     * @return array<string, array{array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        return [
            'no provider' => [['date' => '2026-03-09']],
            'no date' => [['provider' => '7']],
            'provider zero' => [['provider' => '0', 'date' => '2026-03-09']],
            'provider negative' => [['provider' => '-7', 'date' => '2026-03-09']],
            'provider not a number' => [['provider' => '7a', 'date' => '2026-03-09']],
            'date without dashes' => [['provider' => '7', 'date' => '20260309']],
            'date that does not exist' => [['provider' => '7', 'date' => '2026-02-30']],
            'date with a time' => [['provider' => '7', 'date' => '2026-03-09 08:00']],
            'date with a NUL byte' => [['provider' => '7', 'date' => "2026-03-09\0"]],
            'provider as an array' => [['provider' => ['7'], 'date' => '2026-03-09']],
            'date as an array' => [['provider' => '7', 'date' => ['2026-03-09']]],
        ];
    }
}
