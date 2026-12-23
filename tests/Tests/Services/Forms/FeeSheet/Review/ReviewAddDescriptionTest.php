<?php

/**
 * Database-backed tests for the fee sheet review's diagnosis writes: a diagnosis
 * copied from a past visit without a description must not blank the description
 * already on the current visit's line or the title of the matching problem, and
 * a problem created from a diagnosis is linked to the visit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\FeeSheet\Review;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Forms\FeeSheet\Review\CodeInfo;
use PHPUnit\Framework\TestCase;

final class ReviewAddDescriptionTest extends TestCase
{
    // A patient and an encounter number no real record uses.
    private const PID = 990099;
    private const ENCOUNTER = 990099018;
    private const CODE = 'C50.911';
    private const TEXT = 'Malignant neoplasm of right female breast';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Loaded here rather than at the top of the file: the file's own require of
        // custom/code_types.inc.php needs the app's globals, which Rector doesn't have
        // when it loads this class.
        require_once __DIR__ . '/../../../../../../interface/forms/fee_sheet/review/fee_sheet_queries.php';
    }

    protected function setUp(): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (date, pid, encounter, uuid) VALUES ('2026-12-01 09:00:00', ?, ?, UNHEX(REPLACE(UUID(), '-', '')))",
            [self::PID, self::ENCOUNTER]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM uuid_registry WHERE table_name = 'issue_encounter' AND uuid IN (SELECT uuid FROM issue_encounter WHERE pid = ?)",
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM issue_encounter WHERE pid = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM lists WHERE pid = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM lists_touch WHERE pid = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM billing WHERE encounter = ?", [self::ENCOUNTER]);
        QueryUtils::sqlStatementThrowException("DELETE FROM form_encounter WHERE encounter = ?", [self::ENCOUNTER]);
    }

    public function testABlankDescriptionKeepsTheLineText(): void
    {
        $this->addBillingLine();

        create_diags(self::PID, self::ENCOUNTER, [new CodeInfo(self::CODE, 'ICD10', '')]);

        $this->assertSame(self::TEXT, $this->lineText());
    }

    public function testADescriptionStillReplacesTheLineText(): void
    {
        $this->addBillingLine();

        create_diags(self::PID, self::ENCOUNTER, [new CodeInfo(self::CODE, 'ICD10', 'Breast cancer, right')]);

        $this->assertSame('Breast cancer, right', $this->lineText());
    }

    public function testABlankDescriptionKeepsTheProblemTitle(): void
    {
        $problemId = QueryUtils::sqlInsert(
            "INSERT INTO lists (date, begdate, type, pid, diagnosis, title, modifydate) VALUES (NOW(), '2026-01-01', 'medical_problem', ?, ?, ?, NOW())",
            [self::PID, 'ICD10:' . self::CODE, self::TEXT]
        );

        update_issues(self::PID, self::ENCOUNTER, [new CodeInfo(self::CODE, 'ICD10', '')]);

        $this->assertSame(
            self::TEXT,
            QueryUtils::fetchSingleValue("SELECT title FROM lists WHERE id = ?", 'title', [$problemId])
        );
        $this->assertEquals(
            1,
            QueryUtils::fetchSingleValue(
                "SELECT COUNT(*) AS n FROM issue_encounter WHERE pid = ? AND encounter = ? AND list_id = ?",
                'n',
                [self::PID, self::ENCOUNTER, $problemId]
            ),
            'the problem is still linked to the visit'
        );
    }

    public function testACreatedProblemIsLinkedToTheVisit(): void
    {
        $diagnosis = new CodeInfo(self::CODE, 'ICD10', self::TEXT);
        $diagnosis->create_problem = true;

        update_issues(self::PID, self::ENCOUNTER, [$diagnosis]);

        $problemId = QueryUtils::fetchSingleValue(
            "SELECT id FROM lists WHERE pid = ? AND type = 'medical_problem' AND diagnosis = ?",
            'id',
            [self::PID, 'ICD10:' . self::CODE]
        );
        $this->assertNotNull($problemId, 'the problem is created');
        $this->assertEquals(
            [['encounter' => self::ENCOUNTER, 'list_id' => $problemId]],
            QueryUtils::fetchRecords(
                "SELECT encounter, list_id FROM issue_encounter WHERE pid = ?",
                [self::PID]
            ),
            'the new problem is linked to the visit, not the visit to the problem'
        );
    }

    private function addBillingLine(): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, code_text, pid, encounter, activity) VALUES (NOW(), 'ICD10', ?, ?, ?, ?, 1)",
            [self::CODE, self::TEXT, self::PID, self::ENCOUNTER]
        );
    }

    private function lineText(): mixed
    {
        return QueryUtils::fetchSingleValue(
            "SELECT code_text FROM billing WHERE encounter = ? AND code = ?",
            'code_text',
            [self::ENCOUNTER, self::CODE]
        );
    }
}
