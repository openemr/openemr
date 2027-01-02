<?php

/**
 * Database-backed tests for care plan fixture cleanup.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Fixtures;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class CarePlanFixtureManagerTest extends TestCase
{
    public function testRemovalPreservesRowsThatShareTheFixtureId(): void
    {
        $manager = new CarePlanFixtureManager();
        $carePlanId = null;
        $patientId = null;

        try {
            $manager->installFixtures();
            $patientId = self::toInt(QueryUtils::fetchSingleValue(
                'SELECT pid FROM patient_data WHERE pubpid = ?',
                'pid',
                ['test-fixture-789456']
            ));
            $carePlanId = self::toInt(QueryUtils::fetchSingleValue(
                'SELECT id FROM form_care_plan WHERE pid = ? AND description = ?',
                'id',
                [$patientId, 'test-fixture-xray']
            ));

            $otherPatientId = $patientId + 1;
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO form_care_plan (id, pid, description) VALUES (?, ?, ?), (?, ?, ?)',
                [
                    $carePlanId,
                    $otherPatientId,
                    'test-fixture-xray',
                    $carePlanId,
                    $patientId,
                    'test-fixture-unrelated',
                ]
            );

            $manager->removeFixtures();

            self::assertSame(1, self::countCarePlanRows($carePlanId, $otherPatientId, 'test-fixture-xray'));
            self::assertSame(1, self::countCarePlanRows($carePlanId, $patientId, 'test-fixture-unrelated'));
        } finally {
            if ($carePlanId !== null && $patientId !== null) {
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM form_care_plan WHERE id = ? AND '
                        . '((pid = ? AND description = ?) OR (pid = ? AND description = ?))',
                    [
                        $carePlanId,
                        $patientId + 1,
                        'test-fixture-xray',
                        $patientId,
                        'test-fixture-unrelated',
                    ]
                );
            }
            $manager->removeFixtures();
        }
    }

    private static function countCarePlanRows(int $id, int $pid, string $description): int
    {
        return self::toInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS cnt FROM form_care_plan WHERE id = ? AND pid = ? AND description = ?',
            'cnt',
            [$id, $pid, $description]
        ));
    }

    private static function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('Expected an integer database value.');
    }
}
