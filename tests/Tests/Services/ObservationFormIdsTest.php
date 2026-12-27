<?php

/**
 * Database tests for handing out Observation form ids from one sequence row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\ObservationFormIds;
use PHPUnit\Framework\TestCase;

final class ObservationFormIdsTest extends TestCase
{
    private ?int $saved = null;

    protected function setUp(): void
    {
        $this->saved = self::int(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_observation_sequence`', 'id'));
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `form_observation_sequence`');
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `form_observation_sequence` (`id`) VALUES (?)',
            [max($this->saved ?? 0, self::sequence())]
        );
    }

    public function testEachIdIsNewAndAboveEveryObservationRow(): void
    {
        $ids = new ObservationFormIds();

        $first = $ids->next();
        $second = $ids->next();

        $this->assertGreaterThan(self::largestRowId(), $first);
        $this->assertSame($first + 1, $second);
        $this->assertSame($second, self::sequence(), 'the sequence keeps the last id given');
    }

    public function testASequenceBehindTheTableStillSkipsTheIdsInUse(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `form_observation_sequence` SET `id` = 0');

        $this->assertSame(self::largestRowId() + 1, (new ObservationFormIds())->next());
    }

    public function testARolledBackSaveGivesItsIdBack(): void
    {
        $before = self::sequence();
        try {
            QueryUtils::inTransaction(function (): never {
                (new ObservationFormIds())->next();
                throw new \RuntimeException('the save fails');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame($before, self::sequence());
    }

    public function testWithNoSequenceRowItRefusesRatherThanGuess(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `form_observation_sequence`');

        $this->expectException(\RuntimeException::class);
        (new ObservationFormIds())->next();
    }

    private static function sequence(): int
    {
        return self::int(QueryUtils::fetchSingleValue('SELECT MAX(`id`) AS `id` FROM `form_observation_sequence`', 'id')) ?? 0;
    }

    private static function largestRowId(): int
    {
        return self::int(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(`id`), 0) AS `id` FROM `form_observation`', 'id')) ?? 0;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? intval($value) : null);
    }
}
