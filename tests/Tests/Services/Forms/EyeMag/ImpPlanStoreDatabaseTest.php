<?php

/**
 * Saving the eye exam's Impression/Plan list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Forms\EyeMag\ImpPlanStore;
use PHPUnit\Framework\TestCase;

final class ImpPlanStoreDatabaseTest extends TestCase
{
    /** A form id and pid well above what the test database hands out. */
    private const FORM_ID = 990000001;
    private const PID = 990000001;

    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    public function testTheListIsStoredInOrder(): void
    {
        $skipped = ImpPlanStore::replace(self::FORM_ID, self::PID, [
            $this->item('Cataract OU', 'Discussed surgery'),
            $this->item('Dry eye', 'Artificial tears QID'),
        ]);

        $this->assertSame([
            ['title' => 'Cataract OU', 'plan' => 'Discussed surgery', 'IMPPLAN_order' => '0'],
            ['title' => 'Dry eye', 'plan' => 'Artificial tears QID', 'IMPPLAN_order' => '1'],
        ], $this->stored());
        $this->assertSame([], $skipped);
    }

    public function testASaveReplacesTheWholeList(): void
    {
        ImpPlanStore::replace(self::FORM_ID, self::PID, [
            $this->item('Cataract OU', 'Discussed surgery'),
            $this->item('Dry eye', 'Artificial tears QID'),
        ]);
        ImpPlanStore::replace(self::FORM_ID, self::PID, [
            $this->item('Dry eye', 'Artificial tears QID, punctal plugs next visit'),
        ]);

        $this->assertSame([
            ['title' => 'Dry eye', 'plan' => 'Artificial tears QID, punctal plugs next visit', 'IMPPLAN_order' => '0'],
        ], $this->stored());
    }

    public function testAnEmptyListClearsIt(): void
    {
        ImpPlanStore::replace(self::FORM_ID, self::PID, [$this->item('Cataract OU', 'Discussed surgery')]);
        ImpPlanStore::replace(self::FORM_ID, self::PID, []);

        $this->assertSame([], $this->stored());
    }

    public function testADuplicateItemIsStoredOnceAndReported(): void
    {
        $skipped = ImpPlanStore::replace(self::FORM_ID, self::PID, [
            $this->item('Cataract OU', 'Discussed surgery'),
            $this->item('Dry eye', 'Artificial tears QID'),
            $this->item('Cataract OU', 'Discussed surgery'),
        ]);

        $this->assertCount(2, $this->stored());
        $this->assertSame([2], $skipped);
    }

    /**
     * @return array<string, string>
     */
    private function item(string $title, string $plan): array
    {
        return [
            'title' => $title,
            'code' => '',
            'codetype' => '',
            'codedesc' => '',
            'codetext' => '',
            'plan' => $plan,
            'PMSFH_link' => '',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        $rows = [];
        $sql = <<<'SQL'
            SELECT
                title,
                plan,
                CAST(IMPPLAN_order AS CHAR) AS item_order
            FROM form_eye_mag_impplan
            WHERE form_id = ? AND pid = ?
            ORDER BY IMPPLAN_order
            SQL;
        $result = QueryUtils::sqlStatementThrowException($sql, [self::FORM_ID, self::PID]);
        while ($row = QueryUtils::fetchArrayFromResultSet($result)) {
            $rows[] = [
                'title' => $row['title'],
                'plan' => $row['plan'],
                'IMPPLAN_order' => $row['item_order'],
            ];
        }
        return $rows;
    }

    private function clear(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM form_eye_mag_impplan WHERE form_id = ? AND pid = ?',
            [self::FORM_ID, self::PID]
        );
    }
}
