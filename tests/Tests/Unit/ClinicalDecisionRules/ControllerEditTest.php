<?php

/**
 * Tests for the Clinical Decision Rules edit controller
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Stephen Nielson <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Unit\ClinicalDecisionRules;

use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\Controller\ControllerEdit;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CodeManager;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\Rule;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleManager;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleType;
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\TestCase;

class ControllerEditTest extends TestCase
{
    private $controller;
    private \PHPUnit\Framework\MockObject\MockObject $ruleManagerMock;
    private \PHPUnit\Framework\MockObject\MockObject $codeManagerMock;

    protected function setUp(): void
    {
        // ControllerEdit reaches into `$_GET`/`$_POST` via `Common::get()`/
        // `Common::post()`, which now caches the Symfony Request built from
        // those globals. Each test in this class mutates the superglobals
        // before invoking the controller, so drop the snapshot up front
        // to make sure those mutations are seen.
        Common::resetRequestCache();

        $this->ruleManagerMock = $this->createMock(RuleManager::class);
        $this->codeManagerMock = $this->createMock(CodeManager::class);

        // Injecting mocks into the ControllerEdit class
        $this->controller = new class ($this->ruleManagerMock, $this->codeManagerMock) extends ControllerEdit {
            public function __construct(RuleManager $ruleManager, CodeManager $codeManager)
            {
                $this->ruleManager = $ruleManager;
                $this->codeManager = $codeManager;
                parent::__construct();
            }
        };
    }

    public function testActionSummary(): void
    {
        $_GET['id'] = 'test_rule_id';

        $ruleMock = $this->createMock(Rule::class);
        $this->ruleManagerMock->method('getRule')->with('test_rule_id')->willReturn($ruleMock);

        $this->controller->actionSummary();

        $this->assertEquals($ruleMock, $this->controller->viewBean->rule);
        $this->assertEquals("summary.php", $this->controller->viewBean->_view);
    }

    public function testActionSubmitSummaryWithNewRule(): void
    {
        $values = [
            'title' => 'Test Title'
            ,'developer' => 'Test Developer'
            ,'funding_source' => 'Test Funding'
            ,'release' => 'Test Release'
            ,'web_reference' => 'http://test.com'
            ,'bibliographic_citation' => 'Test Citation'
            ,'linked_referential_cds' => 'Test Linked CDS'
            ,'patient_dob_usage' => 'Test DOB is used'
            ,'patient_ethnicity_usage' => 'Test Eth is used'
            ,'patient_health_status_usage' => 'Test Health Status is used'
            ,'patient_gender_identity_usage' => 'Test Gender Identity is used'
            ,'patient_language_usage' => 'Test Language is used'
            ,'patient_race_usage' => 'Test Race is used'
            ,'patient_sex_usage' => 'Test Sex is used'
            ,'patient_sexual_orientation_usage' => 'Test Sexual Orientation is used'
            ,'patient_sodh_usage' => 'Test SODH is used'
            ,'ruleTypes' => [RuleType::PASSIVE_ALERT, RuleType::ACTIVE_ALERT]
        ];
        foreach ($values as $key => $value) {
            $_POST['fld_' . $key] = $value;
        }

        // TODO: This isn't a true unit test as it relies on another function... can we fix this?
        $expectedRuleId = 2;
        $fullExpectedRuleId = 'rule_' . $expectedRuleId;

        $this->ruleManagerMock->expects($this->atLeast(1))
            ->method('newRule')
            ->willReturn(new Rule());

        $this->ruleManagerMock->expects($this->once())
            ->method('updateSummaryForRule')
            ->with(self::callback(function ($rule) use ($values): bool {
                self::assertInstanceOf(Rule::class, $rule);
                foreach ($values as $key => $value) {
                    $this->assertEquals($value, $rule->$key);
                }
                $this->assertEmpty($rule->id);
                return true;
            }))
            ->willReturn($fullExpectedRuleId);

        $this->controller->actionSubmitSummary();
        $this->assertSame(
            'index.php?' . QueryString::build(['action' => 'edit!intervals', 'id' => $fullExpectedRuleId]),
            $this->controller->viewBean->_redirect,
        );
    }

    public function testActionIntervals(): void
    {
        $_GET['id'] = 'test_rule_id';

        $ruleMock = $this->createMock(Rule::class);
        $this->ruleManagerMock->method('getRule')->with('test_rule_id')->willReturn($ruleMock);

        $this->controller->actionIntervals();

        $this->assertEquals($ruleMock, $this->controller->viewBean->rule);
        $this->assertEquals("intervals.php", $this->controller->viewBean->_view);
    }

    public function testActionSubmitIntervals(): void
    {
        $_POST['id'] = 'test_rule_id';

        $ruleMock = $this->createMock(Rule::class);
        $this->ruleManagerMock->method('getRule')->with('test_rule_id')->willReturn($ruleMock);

        $this->controller->actionSubmitIntervals();
        $this->assertSame(
            'index.php?' . QueryString::build(['action' => 'detail!view', 'id' => 'test_rule_id']),
            $this->controller->viewBean->_redirect,
        );
        $this->markTestIncomplete("Test needs to check if the intervals are updated");
    }

    public function testActionFilter(): void
    {
        $_GET['id'] = 'test_rule_id';
        $_GET['guid'] = 'test_guid';

        $ruleMock = $this->createMock(Rule::class);
        $criteriaMock = $this->createMock(RuleCriteria::class);

        $this->ruleManagerMock->method('getRule')->with('test_rule_id')->willReturn($ruleMock);
        $this->ruleManagerMock->method('getRuleFilterCriteria')->with($ruleMock, 'test_guid')->willReturn($criteriaMock);

        $this->controller->actionFilter();

        $this->assertEquals($ruleMock, $this->controller->viewBean->rule);
        $this->assertEquals("filter", $this->controller->viewBean->type);
        $this->assertEquals($criteriaMock, $this->controller->viewBean->criteria);
    }
}
