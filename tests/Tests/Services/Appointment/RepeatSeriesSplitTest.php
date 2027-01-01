<?php

/**
 * Database test: RepeatSeriesSplit tells listeners about a replacement only once it is committed,
 * and undoes the series change when a replacement fails.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

use DomainException;
use OpenEMR\Appointment\RepeatSeriesSplit;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RepeatSeriesSplitTest extends TestCase
{
    private const TITLE = 'RepeatSeriesSplitTest';
    private const MULTIPLE = 990414;

    protected function setUp(): void
    {
        $this->removeRows();
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    #[Test]
    public function replacementsAreInsertedInTheTransactionAndTrackedAfterIt(): void
    {
        $steps = [];
        $nextId = 100;
        $split = new RepeatSeriesSplit(
            insert: static function (array $args) use (&$steps, &$nextId): int {
                $steps[] = ['insert', $args['name'], QueryUtils::isInTransaction()];
                return ++$nextId;
            },
            track: static function (int $eventId, array $args) use (&$steps): void {
                $steps[] = ['track ' . $eventId, $args['name'], QueryUtils::isInTransaction()];
            },
        );

        $split->current($this->series(), RepeatSeriesSplit::date('2031-03-17'), static fn(): array => [['name' => 'a'], ['name' => 'b']]);

        $this->assertSame([
            ['insert', 'a', true],
            ['insert', 'b', true],
            ['track 101', 'a', false],
            ['track 102', 'b', false],
        ], $steps);
        $this->assertSame([['2031-06-30', '20310317'], ['2031-06-30', '20310317']], $this->seriesNow());
    }

    #[Test]
    #[DataProvider('scopes')]
    public function aFailedInsertUndoesTheSeriesChange(string $scope, bool $wholeSeries): void
    {
        $eventId = $this->series();
        $before = $this->seriesNow();
        $tracked = 0;
        $split = new RepeatSeriesSplit(
            insert: static fn(array $args): int => $args['name'] === 'b' ? throw new RuntimeException('no replacement') : 101,
            track: static function () use (&$tracked): void {
                $tracked++;
            },
        );
        $replacements = static fn(): array => [['name' => 'a'], ['name' => 'b']];
        $date = RepeatSeriesSplit::date('2031-03-17');

        try {
            $scope === 'current'
                ? $split->current($eventId, $date, $replacements)
                : $split->future($eventId, $date, $wholeSeries, $replacements);
            self::fail('The failure must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('no replacement', $e->getMessage());
        }

        $this->assertSame($before, $this->seriesNow());
        $this->assertSame(0, $tracked);
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    #[Test]
    public function aSplitWithNoReplacementIsRefused(): void
    {
        $eventId = $this->series();
        $before = $this->seriesNow();
        $split = new RepeatSeriesSplit(static fn(array $args): int => 101, static function (): void {
        });

        try {
            $split->future($eventId, RepeatSeriesSplit::date('2031-03-17'), true, static fn(): array => []);
            self::fail('A split must have a replacement');
        } catch (DomainException) {
            $this->assertSame($before, $this->seriesNow());
        }
    }

    #[Test]
    #[DataProvider('notDates')]
    public function aSplitNeedsADate(string $selectedDate): void
    {
        $this->expectException(DomainException::class);
        RepeatSeriesSplit::date($selectedDate);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scopes(): array
    {
        return [
            'current' => ['current', false],
            'future' => ['future', false],
            'future from the first date' => ['future', true],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notDates(): array
    {
        return ['blank' => [''], 'text' => ['soon'], 'no such day' => ['2031-02-30']];
    }

    /**
     * A series for two providers; returns its first row.
     */
    private function series(): int
    {
        $eventIds = [];
        foreach (['990423', '990424'] as $providerId) {
            $eventIds[] = QueryUtils::sqlInsert(
                'INSERT INTO openemr_postcalendar_events (pc_multiple, pc_aid, pc_title, pc_eventDate, pc_endDate, pc_recurrtype, pc_recurrspec)'
                . " VALUES (?, ?, ?, '2031-03-03', '2031-06-30', 1, ?)",
                [self::MULTIPLE, $providerId, self::TITLE, serialize(['exdate' => ''])]
            );
        }
        return $eventIds[0];
    }

    /**
     * @return list<array{mixed, mixed}> each row's end date and excluded dates
     */
    private function seriesNow(): array
    {
        $rows = [];
        foreach (QueryUtils::fetchRecords('SELECT pc_endDate, pc_recurrspec FROM openemr_postcalendar_events WHERE pc_title = ? ORDER BY pc_eid', [self::TITLE]) as $row) {
            self::assertIsString($row['pc_recurrspec']);
            $spec = unserialize($row['pc_recurrspec'], ['allowed_classes' => false]);
            self::assertIsArray($spec);
            $rows[] = [$row['pc_endDate'], $spec['exdate']];
        }
        return $rows;
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::TITLE]);
    }
}
