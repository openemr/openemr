<?php

/**
 * Source check that the custom report requires patients/med before it renders any posted issue, and the issue ACL of each issue type.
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

    /**
     * Offset of the guard in the issue branch, after checking that its own block is only a continue.
     */
    private function assertGuardSkipsTheIssue(string $branch, string $condition): int
    {
        $guard = strpos($branch, 'if (' . $condition . ') {');
        $this->assertIsInt($guard, 'the issue branch checks ' . $condition);
        $this->assertMatchesRegularExpression(
            '/\A\s*continue;\s*\}/',
            substr($branch, $guard + strlen('if (' . $condition . ') {')),
            'the block for ' . $condition . ' skips the issue'
        );
        return $guard;
    }

    private function renderOffset(string $branch): int
    {
        $render = strpos($branch, 'echo "<div class=\'text issue\'>"');
        $this->assertIsInt($render, 'the issue branch renders the issue');
        return $render;
    }

    #[Test]
    public function everyPostedIssueRequiresMedicalPermission(): void
    {
        $branch = self::issueBranch();
        $guard = $this->assertGuardSkipsTheIssue($branch, "!AclMain::aclCheckCore('patients', 'med')");
        $this->assertLessThan($this->renderOffset($branch), $guard, 'the permission check runs before the issue is rendered');
    }

    #[Test]
    public function everyIssueTypeStillNeedsItsOwnIssuePermission(): void
    {
        $branch = self::issueBranch();
        $type = strpos($branch, "\$issueType = is_string(\$irow['type'] ?? null) ? \$irow['type'] : '';");
        $this->assertIsInt($type, 'the issue type comes from the issue row');
        $guard = $this->assertGuardSkipsTheIssue(
            $branch,
            "\$issueType !== '' && !AclMain::aclCheckIssue(\$issueType)"
        );
        $this->assertLessThan($guard, $type, 'the issue type is read before its permission is checked');
        $this->assertLessThan($this->renderOffset($branch), $guard, 'the issue type check runs before the issue is rendered');
    }
}
