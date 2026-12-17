<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalDecisionRules;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class DatabaseTargetExclusionTest extends TestCase
{
    public function testMatchingExclusionSatisfiesOnlyItsOwnTargetGroup(): void
    {
        require_once dirname(__DIR__, 4) . '/library/clinical_rules.php';

        QueryUtils::sqlStatementThrowException(
            'CREATE TEMPORARY TABLE rule_target (
                id VARCHAR(31), group_id INT, include_flag INT, required_flag INT,
                method VARCHAR(31), value VARCHAR(255), `interval` INT DEFAULT 0
            )'
        );
        try {
            QueryUtils::sqlStatementThrowException(
                'CREATE TEMPORARY TABLE rule_patient_data (
                    pid BIGINT, date DATETIME, category VARCHAR(31), item VARCHAR(31),
                    complete VARCHAR(31), result VARCHAR(255)
                )'
            );
            try {
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO rule_target (id, group_id, include_flag, required_flag, method, value) VALUES
                    ('example', 1, 1, 1, 'target_database', 'CUSTOM::example::completed::yes::ge::1'),
                    ('example', 2, 1, 1, 'target_database', 'CUSTOM::example::completed::yes::ge::1'),
                    ('example', 2, 0, 0, 'target_database', 'CUSTOM::example::exempt::yes::ge::1')"
                );
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO rule_patient_data (pid, date, category, item, complete) VALUES
                    (11, '2024-01-01', 'example', 'exempt', 'yes'),
                    (12, '2024-01-01', 'example', 'completed', 'yes')"
                );

                $date = '2024-02-01 00:00:00';
                self::assertFalse(\test_targets(11, 'example', '1', $date, $date));
                self::assertTrue(\test_targets(12, 'example', '2', $date, $date));
                self::assertFalse(\test_targets(13, 'example', '2', $date, $date));
                self::assertTrue(\test_targets(11, 'example', '2', $date, $date));
            } finally {
                QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE rule_patient_data');
            }
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE rule_target');
        }
    }
}
