<?php

/**
 * Source check that the custom report requires patients/med before it renders any posted issue, and keeps the medication issue permission for medication rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Reports;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The selection page offers the Issues section only to users with patients/med, but a direct
 * POST of issue_N skips that page. custom_report.php needs a session and a database to run, so
 * this test reads the issue branch of its source.
 */
#[Group('isolated')]
final class CustomReportIssuePermissionTest extends TestCase
{
    private const CUSTOM_REPORT = __DIR__ . '/../../../../interface/patient_file/report/custom_report.php';

    private static function issueBranch(): string
    {
        $source = file_get_contents(self::CUSTOM_REPORT);
        self::assertIsString($source, 'custom_report.php is readable');
        $start = strpos($source, 'str_starts_with((string) $key, "issue_")');
        self::assertIsInt($start, 'custom_report.php renders posted issues');
        $end = strpos($source, "// end if('issue_')", $start);
        self::assertIsInt($end, 'the issue branch has a marked end');
        return substr($source, $start, $end - $start);
    }

    #[Test]
    public function everyPostedIssueRequiresMedicalPermission(): void
    {
        $branch = self::issueBranch();
        $guard = strpos($branch, "if (!AclMain::aclCheckCore('patients', 'med')) {");
        $this->assertIsInt($guard, 'the issue branch refuses users without patients/med');
        $render = strpos($branch, 'echo "<div class=\'text issue\'>"');
        $this->assertIsInt($render, 'the issue branch renders the issue');
        $this->assertLessThan($render, $guard, 'the permission check runs before the issue is rendered');
        $this->assertStringContainsString('continue;', substr($branch, $guard, $render - $guard));
    }

    #[Test]
    public function medicationRowsStillNeedTheMedicationIssuePermission(): void
    {
        $branch = self::issueBranch();
        $this->assertMatchesRegularExpression(
            '/\(\$irow\[\'type\'\] \?\? \'\'\) === \'medication\' && !AclMain::aclCheckIssue\(\'medication\'\)/',
            $branch
        );
    }
}
