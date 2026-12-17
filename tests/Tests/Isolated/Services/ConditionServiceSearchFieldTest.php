<?php

/**
 * ConditionServiceSearchFieldTest
 *
 * Validates that ConditionService::getAll() correctly converts UUID string
 * search parameters to TokenSearchField objects and unsets them before the
 * foreach loop to prevent overwrite.
 *
 * Regression test for GitHub issue #10827: the foreach loop in getAll()
 * was overwriting the correct TokenSearchField('puuid') with a
 * StringSearchField because the original $search['puuid'] was not unset.
 *
 * This test inspects the source code to verify the fix is in place,
 * since the service requires a database connection for full integration testing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 *
 * AI-Generated Code Notice: This file contains code generated with
 * assistance from Claude Code (Anthropic). The code has been reviewed
 * and tested by the contributor.
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use PHPUnit\Framework\TestCase;

final class ConditionServiceSearchFieldTest extends TestCase
{
    private string $conditionServiceContent = '';
    private string $allergyServiceContent = '';

    protected function setUp(): void
    {
        $resolvedCondition = realpath(__DIR__ . '/../../../../src/Services/ConditionService.php');
        if (!is_string($resolvedCondition)) {
            $this->markTestSkipped('ConditionService.php not found');
        }
        $content = file_get_contents($resolvedCondition);
        if ($content === false) {
            $this->markTestSkipped('Failed to read ConditionService.php');
        }
        $this->conditionServiceContent = $content;

        $resolvedAllergy = realpath(__DIR__ . '/../../../../src/Services/AllergyIntoleranceService.php');
        if (!is_string($resolvedAllergy)) {
            $this->markTestSkipped('AllergyIntoleranceService.php not found');
        }
        $content = file_get_contents($resolvedAllergy);
        if ($content === false) {
            $this->markTestSkipped('Failed to read AllergyIntoleranceService.php');
        }
        $this->allergyServiceContent = $content;
    }

    /**
     * ConditionService must unset $search['puuid'] after creating TokenSearchField
     * to prevent the foreach loop from overwriting it with a StringSearchField.
     */
    public function testConditionServiceUnsetsPuuidBeforeForeach(): void
    {
        $content = $this->conditionServiceContent;

        // The TokenSearchField creation for puuid must be followed by unset
        // before the foreach loop
        $pattern = '/TokenSearchField\s*\(\s*[\'"]puuid[\'"]\s*,.*?\);\s*\n\s*unset\s*\(\s*\$search\s*\[\s*[\'"]puuid[\'"]\s*\]\s*\)/s';
        $this->assertMatchesRegularExpression(
            $pattern,
            $content,
            'ConditionService must unset $search[\'puuid\'] after creating TokenSearchField to prevent foreach overwrite'
        );
    }

    /**
     * ConditionService must convert condition_uuid to TokenSearchField
     * for proper binary UUID comparison.
     */
    public function testConditionServiceConvertsConditionUuidToTokenSearchField(): void
    {
        $content = $this->conditionServiceContent;

        $this->assertStringContainsString(
            "TokenSearchField('condition_uuid'",
            $content,
            'ConditionService::getAll() must convert condition_uuid to TokenSearchField for binary comparison'
        );

        // Must also unset to prevent foreach overwrite
        $pattern = '/TokenSearchField\s*\(\s*[\'"]condition_uuid[\'"]\s*,.*?\);\s*\n\s*unset\s*\(\s*\$search\s*\[\s*[\'"]condition_uuid[\'"]\s*\]\s*\)/s';
        $this->assertMatchesRegularExpression(
            $pattern,
            $content,
            'ConditionService must unset $search[\'condition_uuid\'] after creating TokenSearchField'
        );
    }

    /**
     * AllergyIntoleranceService must convert allergy_uuid to TokenSearchField
     * for proper binary UUID comparison.
     */
    public function testAllergyServiceConvertsAllergyUuidToTokenSearchField(): void
    {
        $content = $this->allergyServiceContent;

        $this->assertStringContainsString(
            "TokenSearchField('allergy_uuid'",
            $content,
            'AllergyIntoleranceService::getAll() must convert allergy_uuid to TokenSearchField for binary comparison'
        );

        // Must also unset to prevent foreach overwrite
        $pattern = '/TokenSearchField\s*\(\s*[\'"]allergy_uuid[\'"]\s*,.*?\);\s*\n\s*unset\s*\(\s*\$search\s*\[\s*[\'"]allergy_uuid[\'"]\s*\]\s*\)/s';
        $this->assertMatchesRegularExpression(
            $pattern,
            $content,
            'AllergyIntoleranceService must unset $search[\'allergy_uuid\'] after creating TokenSearchField'
        );
    }

    /**
     * AllergyIntoleranceService must unset $search['puuid'] after creating
     * TokenSearchField (verify the existing fix is not regressed).
     */
    public function testAllergyServiceUnsetsPuuidBeforeForeach(): void
    {
        $content = $this->allergyServiceContent;

        $pattern = '/TokenSearchField\s*\(\s*[\'"]puuid[\'"]\s*,\s*\$search\s*\[\s*[\'"]puuid[\'"]\s*\]\s*,\s*true\s*\);\s*\n\s*unset\s*\(\s*\$search\s*\[\s*[\'"]puuid[\'"]\s*\]\s*\)/s';
        $this->assertMatchesRegularExpression(
            $pattern,
            $content,
            'AllergyIntoleranceService must unset $search[\'puuid\'] after creating TokenSearchField'
        );
    }
}
