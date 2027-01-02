<?php

/**
 * Isolated unit tests for DirectEncounterSensitivityLookup.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\DirectEncounterSensitivityLookup;
use PHPUnit\Framework\TestCase;

final class DirectEncounterSensitivityLookupTest extends TestCase
{
    public function testCachesSensitivityPerPatientAndEncounter(): void
    {
        $queries = 0;
        $seenSql = [];
        $lookup = new DirectEncounterSensitivityLookup(
            static function (string $sql, array $binds) use (&$queries, &$seenSql): array|false {
                $queries++;
                $seenSql[] = $sql;
                if ($binds === [5, 10]) {
                    return ['sensitivity' => 'high'];
                }
                if ($binds === [5, 11]) {
                    return ['sensitivity' => null];
                }

                return false;
            }
        );

        $this->assertSame('high', $lookup->getSensitivity(5, 10));
        $this->assertSame('high', $lookup->getSensitivity(5, 10));
        $this->assertSame('', $lookup->getSensitivity(5, 11));
        $this->assertNull($lookup->getSensitivity(5, 99));
        $this->assertNull($lookup->getSensitivity(5, 99));
        $this->assertSame(3, $queries);
        foreach ($seenSql as $sql) {
            $this->assertStringContainsString('FROM form_encounter', $sql);
        }
    }

    public function testCachesGroupSensitivity(): void
    {
        $queries = 0;
        $seenSql = [];
        $lookup = new DirectEncounterSensitivityLookup(
            static function (string $sql, array $binds) use (&$queries, &$seenSql): array|false {
                $queries++;
                $seenSql[] = $sql;

                return $binds === [2, 20] ? ['sensitivity' => 'normal'] : false;
            }
        );

        $this->assertSame('normal', $lookup->getGroupSensitivity(2, 20));
        $this->assertSame('normal', $lookup->getGroupSensitivity(2, 20));
        $this->assertNull($lookup->getGroupSensitivity(2, 21));
        $this->assertSame(2, $queries);
        foreach ($seenSql as $sql) {
            $this->assertStringContainsString('FROM form_groups_encounter', $sql);
        }
    }
}
