<?php

/**
 * A clinical rule whose criteria are all optional applies only when one of them matches.
 *
 * database_check(), lists_check() and procedure_check() return 'continue' when every criterion is
 * optional and none matches, and test_filter() and test_targets() must not count that as a match.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalRules;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../library/clinical_rules.php';

final class OptionalCriteriaTest extends TestCase
{
    private const RULE_ID = 'test_optional_criteria_rule';
    private const PROBLEM_TITLE = 'Optional criteria test problem';

    private int $pid;

    protected function setUp(): void
    {
        // A new pid, so tearDown() removes only this test's rows (MAX is NULL on an empty table).
        $maxPid = QueryUtils::fetchSingleValue("SELECT MAX(`pid`) AS `max` FROM `patient_data`", 'max');
        $this->pid = (is_numeric($maxPid) ? (int) $maxPid : 0) + 1;
        QueryUtils::sqlInsert(
            "INSERT INTO `patient_data` SET `pid` = ?, `uuid` = ?, `pubpid` = ?, `fname` = 'Optional', `lname` = 'Criteria', "
            . "`DOB` = '1980-01-01', `sex` = 'Female'",
            [$this->pid, UuidRegistry::getRegistryForTable('patient_data')->createUuid(), 'test-optional-criteria-' . $this->pid]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO `lists` SET `pid` = ?, `type` = 'medical_problem', `title` = ?, `date` = ?",
            [$this->pid, self::PROBLEM_TITLE, date('Y-m-d H:i:s', strtotime('-1 day'))]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM `rule_filter` WHERE `id` = ?", [self::RULE_ID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `rule_target` WHERE `id` = ?", [self::RULE_ID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `lists` WHERE `pid` = ?", [$this->pid]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `patient_data` WHERE `pid` = ?", [$this->pid]);
    }

    #[Test]
    #[DataProvider('filterProvider')]
    public function filterAppliesOnlyWhenAnOptionalCriterionMatches(string $method, string $methodDetail, string $value, bool $expected): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `rule_filter` SET `id` = ?, `include_flag` = 1, `required_flag` = 0, `method` = ?, `method_detail` = ?, `value` = ?",
            [self::RULE_ID, $method, $methodDetail, $value]
        );

        $this->assertSame($expected, test_filter($this->pid, self::RULE_ID, date('Y-m-d H:i:s')));
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function filterProvider(): array
    {
        return [
            'lists criterion matches' => ['filt_lists', 'medical_problem', self::PROBLEM_TITLE, true],
            'lists criterion does not match' => ['filt_lists', 'medical_problem', 'No such problem', false],
            'database criterion matches' => ['filt_database', '', '::lists::title::eq::' . self::PROBLEM_TITLE . '::ge::1', true],
            'database criterion does not match' => ['filt_database', '', '::lists::title::eq::No such problem::ge::1', false],
        ];
    }

    #[Test]
    #[DataProvider('targetProvider')]
    public function targetPassesOnlyWhenAnOptionalCriterionMatches(string $value, bool $expected): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `rule_target` SET `id` = ?, `group_id` = 1, `include_flag` = 1, `required_flag` = 0, `method` = 'target_database', `value` = ?, `interval` = 0",
            [self::RULE_ID, $value]
        );

        $this->assertSame($expected, test_targets($this->pid, self::RULE_ID, null, '', date('Y-m-d H:i:s')));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function targetProvider(): array
    {
        return [
            'database criterion matches' => ['::lists::title::eq::' . self::PROBLEM_TITLE . '::ge::1', true],
            'database criterion does not match' => ['::lists::title::eq::No such problem::ge::1', false],
        ];
    }
}
