<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalDecisionRules;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class PatientAlertSelectionTest extends TestCase
{
    public function testOnlyAConfiguredRuleCanBeEnabledByItsPatientOverride(): void
    {
        require_once dirname(__DIR__, 4) . '/library/clinical_rules.php';
        $rule = 'test_' . bin2hex(random_bytes(8));
        $orphan = $rule . '_orphan';
        $pid = 99998931;
        QueryUtils::startTransaction();
        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO clinical_rules (id, pid, passive_alert_flag, active_alert_flag) VALUES '
                . '(?, 0, 0, 1), (?, ?, 1, NULL), (?, ?, 1, 1)',
                [$rule, $rule, $pid, $orphan, $pid]
            );
            $ids = static fn (string $type, int $patient): array => array_column(\resolve_rules_sql($type, $patient), 'id');
            self::assertContains($rule, $ids('passive_alert', $pid));
            self::assertContains($rule, $ids('active_alert', $pid));
            self::assertNotContains($orphan, $ids('passive_alert', $pid));
            self::assertNotContains($rule, $ids('passive_alert', $pid + 1));
            self::assertNotContains($rule, $ids('passive_alert', 0));

            QueryUtils::sqlStatementThrowException('UPDATE clinical_rules SET passive_alert_flag = 0 WHERE id = ? AND pid = ?', [$rule, $pid]);
            self::assertNotContains($rule, $ids('passive_alert', $pid));
        } finally {
            QueryUtils::rollbackTransaction();
        }
    }
}
