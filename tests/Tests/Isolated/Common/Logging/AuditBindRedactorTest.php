<?php

/**
 * A social security number bound into a patient write does not reach the log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use OpenEMR\Common\Logging\AuditBindRedactor;
use PHPUnit\Framework\TestCase;

final class AuditBindRedactorTest extends TestCase
{
    public function testInsertRedactsTheSsColumnAndKeepsTheName(): void
    {
        $statement = 'INSERT INTO patient_data (fname, ss, pid) VALUES (?, ?, ?)';
        $comment = AuditBindRedactor::comment($statement, ['Ada', '123-45-6789', 4]);

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testUpdateRedactsSsAndLeavesTheWhereBind(): void
    {
        $statement = 'UPDATE patient_data SET ss = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, ['999-99-9999', 4]);

        $this->assertStringContainsString("'[redacted]'", $comment);
        $this->assertStringContainsString("'4'", $comment);
        $this->assertStringNotContainsString('999-99-9999', $comment);
    }

    public function testAStatementWithoutThoseColumnsKeepsEveryBind(): void
    {
        $statement = 'UPDATE patient_data SET fname = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, ['Ada', 4]);

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('[redacted]', $comment);
    }

    public function testAQualifiedColumnIsRedacted(): void
    {
        $statement = 'UPDATE patient_data SET patient_data.ss = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testInsertSetRedactsSs(): void
    {
        $statement = 'INSERT INTO patient_data SET fname = ?, ss = ?';
        $comment = AuditBindRedactor::comment($statement, ['Ada', '123-45-6789']);

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testALeadingCommentDoesNotSkipRedaction(): void
    {
        $statement = "/* note */\nUPDATE patient_data SET ss = ? WHERE pid = ?";
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testABooleanBindKeepsItsOldText(): void
    {
        $statement = 'UPDATE patient_data SET fname = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, [true, false]);

        $this->assertStringContainsString("'1'", $comment);
        $this->assertStringContainsString("''", $comment);
        $this->assertStringNotContainsString('bool', $comment);
    }

    public function testNowAndASecondRowStayAligned(): void
    {
        $statement = 'INSERT INTO patient_data (fname, ss) VALUES (NOW(), ?), (?, ?)';
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 'Ada', '999-99-9999']);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('999-99-9999', $comment);
    }

    public function testOnDuplicateRedactsTheAssignedColumn(): void
    {
        $statement = 'INSERT INTO patient_data (fname, ss) VALUES (?, ?) ON DUPLICATE KEY UPDATE ss = ?';
        $comment = AuditBindRedactor::comment($statement, ['Ada', '123-45-6789', '999-99-9999']);

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringNotContainsString('999-99-9999', $comment);
    }

    public function testAQuestionMarkInsideAStringIsNotABind(): void
    {
        $statement = "UPDATE patient_data SET note = 'why?', ss = ? WHERE pid = ?";
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testWhereInsideAStringDoesNotEndTheAssignment(): void
    {
        $statement = "UPDATE patient_data SET note = ' where ', ss = ? WHERE pid = ?";
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testTwoPlaceholdersInOneExpressionBothRedact(): void
    {
        $statement = 'UPDATE patient_data SET ss = COALESCE(?, ?) WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', '999-99-9999', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringNotContainsString('999-99-9999', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testABindBeforeSetDoesNotShiftTheColumn(): void
    {
        $statement = 'UPDATE patient_data JOIN other_table ON other_table.id = ? SET ss = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, [8, '123-45-6789', 4]);

        $this->assertStringContainsString("'8'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }


    public function testAnInsertSelectDuplicateUpdateRedactsTheSsColumn(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM staging WHERE id = ? ON DUPLICATE KEY UPDATE ss = ?',
            ['111-11-1111', 4, '222-22-2222']
        );

        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testInsertSelectRedactsTheSsColumnOnly(): void
    {
        $statement = 'INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM staging WHERE id = ?';
        $comment = AuditBindRedactor::comment($statement, ['123-45-6789', 4]);

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAParenthesizedBindBeforeSetDoesNotShiftTheColumn(): void
    {
        $statement = 'UPDATE patient_data JOIN other_table ON (other_table.id = ?) SET ss = ? WHERE pid = ?';
        $comment = AuditBindRedactor::comment($statement, [8, '123-45-6789', 4]);

        $this->assertStringContainsString("'8'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAParenthesizedSelectStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (SELECT fname, ? FROM staging WHERE id = ?)',
            ['123-45-6789', 4]
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testACteBindBeforeTheSelectListDoesNotShiftSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) WITH cte AS (SELECT ? AS fname) SELECT fname, ? FROM cte',
            ['Ada', '123-45-6789']
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testAnUpdateAfterWithStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'WITH cte AS (SELECT pid FROM other WHERE code = ?) UPDATE patient_data SET ss = ? WHERE pid IN (SELECT pid FROM cte)',
            [4, '123-45-6789']
        );

        $this->assertStringContainsString("'4'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testAPartitionClauseIsNotTheColumnList(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data PARTITION (p0) (fname, ss) VALUES (?, ?)',
            ['Ada', '123-45-6789']
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testADoubleDashInsideANumberIsNotAComment(): void
    {
        $comment = AuditBindRedactor::comment(
            'UPDATE patient_data SET pid = 1--2, ss = ? WHERE id = ?',
            ['123-45-6789', 4]
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAParenthesizedSelectStillRedactsTheDuplicateUpdate(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (ss, fname) (SELECT ?, ?) ON DUPLICATE KEY UPDATE ss = ?',
            ['111-11-1111', 'Ada', '222-22-2222']
        );

        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testEachUnionBranchRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM staging_a UNION ALL SELECT fname, ? FROM staging_b WHERE id = ?',
            ['111-11-1111', '222-22-2222', 4]
        );

        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testATableNamedValueIsNotTheValuesKeyword(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO value (fname, ss) VALUES (?, ?)',
            ['Ada', '123-45-6789']
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testASelectWithoutFromStillRedactsTheDuplicateUpdate(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) SELECT ?, ? ON DUPLICATE KEY UPDATE ss = ?',
            ['Ada', '111-11-1111', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAParenthesizedUnionStillRedactsEachSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (SELECT ?, ?) UNION ALL (SELECT ?, ?)',
            ['Ada', '111-11-1111', 'Bob', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringContainsString("'Bob'", $comment);
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAUnionInsideTheWhereDoesNotSkipTheDuplicateUpdate(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM staging WHERE id IN (SELECT id FROM a UNION SELECT id FROM b) ON DUPLICATE KEY UPDATE ss = ?',
            ['111-11-1111', '222-22-2222']
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testInsertIgnoreOnATableNamedValueStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT IGNORE value (fname, ss) VALUES (?, ?)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAnIntersectBranchStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM a INTERSECT SELECT fname, ? FROM b',
            ['111-11-1111', '222-22-2222']
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testACommonTableInsideTheInsertStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (WITH cte AS (SELECT ? AS fname) SELECT fname, ? FROM cte)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testARecursiveCommonTableNamedValueStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) WITH RECURSIVE value AS (SELECT ? AS fname) SELECT fname, ? FROM value',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testASelectWithoutAColumnListDoesNotRedactTheBind(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (SELECT ss, ? FROM staging)',
            ['Ada']
        );
        $this->assertStringContainsString("'Ada'", $comment);
    }

    public function testAQuotedColumnNamedSelectStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (`select`, ss) VALUES (?, ?)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAQuotedColumnNamedWithStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (`with`, ss) VALUES (?, ?)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testACommonTableColumnListIsNotTheInsertList(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data WITH cte (ss, fname) AS (SELECT ?, ? FROM staging) SELECT ?, fname FROM cte',
            ['x', 'y', 'Ada']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringContainsString("'x'", $comment);
        $this->assertStringNotContainsString('[redacted]', $comment);
    }

    public function testACommonTableNamedValueStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) WITH value AS (SELECT ? AS fname) SELECT fname, ? FROM value',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAnAccentedColumnNameStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (prénom, ss) VALUES (?, ?)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testOrderByInsideABranchDoesNotSkipTheNextSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (SELECT fname, ? FROM a ORDER BY id LIMIT 1) UNION ALL (SELECT fname, ? FROM b)',
            ['111-11-1111', '222-22-2222']
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAnOrderBySubqueryIsNotAnotherSsBind(): void
    {
        $comment = AuditBindRedactor::comment(
            "INSERT INTO patient_data (ss, fname) (SELECT ?, 'Ada' FROM a) ORDER BY (SELECT 1 UNION SELECT ?)",
            ['111-11-1111', 4]
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAQualifiedTableNamedValueStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO openemr.value (fname, ss) VALUES (?, ?)',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testADoublyWrappedUnionStillRedactsEachSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) ((SELECT fname, ? FROM a) UNION ALL (SELECT fname, ? FROM b))',
            ['111-11-1111', '222-22-2222']
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAFromInsideOnePairOfParenthesesStillRedactsTheNextBranch(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (SELECT fname, ? FROM a UNION ALL SELECT fname, ? FROM b)',
            ['111-11-1111', '222-22-2222']
        );
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAUnionInsideOnePairOfParenthesesRedactsEachSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) (SELECT ?, ? UNION ALL SELECT ?, ?)',
            ['Ada', '111-11-1111', 'Bob', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringContainsString("'Bob'", $comment);
        $this->assertStringNotContainsString('111-11-1111', $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testSetOnATableNamedValueStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO value SET fname = ?, ss = ?',
            ['Ada', '222-22-2222']
        );
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('222-22-2222', $comment);
    }

    public function testAnExecutableCommentStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'UPDATE patient_data SET fname = ?, /*!50000 ss = ? */ WHERE pid = ?',
            ['Ada', '123-45-6789', 4]
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testABacktickPartitionTableIsNotThePartitionClause(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO `partition` (fname, ss) VALUES (?, ?)',
            ['Ada', '123-45-6789']
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testADollarInAColumnNameDoesNotShiftSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (a$b, ss) VALUES (?, ?)',
            ['Ada', '123-45-6789']
        );

        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testADoublyWrappedSelectStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) ((SELECT fname, ? FROM staging WHERE id = ?))',
            ['123-45-6789', 4]
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAStarShiftsTheFollowingPlaceholderOntoSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, lname, ss) SELECT n.*, ? FROM (SELECT fname, lname FROM staging) AS n',
            ['123-45-6789']
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
    }

    public function testATimesSignDoesNotShiftTheSocialSecurityBind(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (pid, ss) SELECT pid * ?, ? FROM staging',
            [2, '123-45-6789']
        );

        $this->assertStringContainsString("'2'", $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testAStarInsideTheDerivedTableStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, lname, ss) SELECT n.*, ? FROM (SELECT * FROM staging) AS n',
            ['123-45-6789']
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
    }

    public function testAStarDoesNotRedactTheWhereBind(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, lname, ss) SELECT n.*, ? FROM (SELECT fname, lname FROM staging) AS n WHERE id = ?',
            ['123-45-6789', 4]
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAMariaDbCommentStillRedactsSs(): void
    {
        $comment = AuditBindRedactor::comment(
            'UPDATE patient_data SET /*M! ss = ?, */ fname = ? WHERE pid = ?',
            ['123-45-6789', 'Ada', 4]
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'Ada'", $comment);
        $this->assertStringContainsString("'4'", $comment);
    }

    public function testAPositionalKeyStaysOnItsColumn(): void
    {
        $comment = AuditBindRedactor::comment(
            'INSERT INTO patient_data (fname, ss) VALUES (?, ?)',
            [1 => '123-45-6789']
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
    }
}
