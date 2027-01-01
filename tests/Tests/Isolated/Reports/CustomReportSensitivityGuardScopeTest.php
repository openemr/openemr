<?php

/**
 * Source check that the custom report's shared encounter sensitivity guard is in scope at every
 * check that reads it, and that the portal report keeps printing billing rows without a staff
 * sensitivity guard.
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
 * custom_report.php is procedural and needs a session and a database to run, so this test reads
 * its tokens. getContent() only rewrites asset paths in the buffered output; the report body,
 * including every sensitivity check, runs at file scope after that function ends. Diff hunk
 * headers name getContent() because it is the nearest preceding function, not because the report
 * body is inside it. A guard built inside getContent() would be invisible to the checks.
 */
#[Group('isolated')]
final class CustomReportSensitivityGuardScopeTest extends TestCase
{
    private const CUSTOM_REPORT = __DIR__ . '/../../../../interface/patient_file/report/custom_report.php';
    private const PORTAL_REPORT = __DIR__ . '/../../../../portal/report/portal_custom_report.php';
    private const GUARD = '$sensitivityGuard';

    /**
     * Every $sensitivityGuard token, with whether it sits inside the body of getContent().
     *
     * @return list<array{line: int, inGetContent: bool, assigned: bool}>
     */
    private static function guardTokens(): array
    {
        $source = file_get_contents(self::CUSTOM_REPORT);
        self::assertIsString($source, 'custom_report.php is readable');
        $tokens = token_get_all($source);
        $count = count($tokens);
        $braceDepth = 0;
        $getContentDepth = null;
        $pendingGetContent = false;
        $sawFunction = false;
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = is_array($token) ? $token[0] : $token;
            $text = is_array($token) ? $token[1] : $token;
            if ($id === T_FUNCTION) {
                $sawFunction = true;
                continue;
            }
            if ($sawFunction && $id === T_STRING) {
                $pendingGetContent = $text === 'getContent';
                $sawFunction = false;
                continue;
            }
            if ($sawFunction && $id !== T_WHITESPACE) {
                $sawFunction = false;
            }
            if ($text === '{') {
                $braceDepth++;
                if ($pendingGetContent) {
                    $getContentDepth = $braceDepth;
                    $pendingGetContent = false;
                }
                continue;
            }
            if ($text === '}') {
                if ($getContentDepth !== null && $braceDepth === $getContentDepth) {
                    $getContentDepth = null;
                }
                $braceDepth--;
                continue;
            }
            if ($id === T_VARIABLE && $text === self::GUARD) {
                $assigned = false;
                $j = $i + 1;
                while ($j < $count && (($tokens[$j][0] ?? null) === T_WHITESPACE)) {
                    $j++;
                }
                $next = $tokens[$j] ?? null;
                if ($next === '=') {
                    $assigned = true;
                }
                $out[] = [
                    'line' => $token[2],
                    'inGetContent' => $getContentDepth !== null,
                    'assigned' => $assigned,
                ];
            }
        }
        return $out;
    }

    #[Test]
    public function theGuardIsAssignedOnceOutsideGetContent(): void
    {
        $assignments = array_values(array_filter(self::guardTokens(), static fn(array $t): bool => $t['assigned']));
        $this->assertCount(1, $assignments, 'the shared guard is built exactly once');
        $this->assertFalse($assignments[0]['inGetContent'], 'the shared guard is not built inside getContent()');

        $source = (string) file_get_contents(self::CUSTOM_REPORT);
        $this->assertStringContainsString(self::GUARD . ' = new EncounterSensitivityGuard(new DirectEncounterSensitivityLookup());', $source);
    }

    #[Test]
    public function noSensitivityCheckReadsTheGuardInsideGetContent(): void
    {
        $tokens = self::guardTokens();
        $this->assertGreaterThanOrEqual(6, count($tokens), 'the guard is assigned and read by the sensitivity checks');
        foreach ($tokens as $token) {
            $this->assertFalse($token['inGetContent'], 'line ' . $token['line'] . ' is inside getContent(), which cannot see the shared guard');
        }
    }

    #[Test]
    public function theSearchClosureCapturesTheGuard(): void
    {
        $source = (string) file_get_contents(self::CUSTOM_REPORT);
        $this->assertMatchesRegularExpression('/static function \(array \$row\) use \([^)]*' . preg_quote(self::GUARD, '/') . '[^)]*\)/', $source);
        $this->assertStringNotContainsString('new EncounterSensitivityGuard()', $source, 'no default guard is built per check');
    }

    #[Test]
    public function thePortalReportPrintsBillingWithoutAStaffGuard(): void
    {
        $portal = (string) file_get_contents(self::PORTAL_REPORT);
        $this->assertStringContainsString('printPatientBilling($pid);', $portal);
        $this->assertStringNotContainsString('printPatientBilling($pid, ', $portal);
        $staff = (string) file_get_contents(self::CUSTOM_REPORT);
        $this->assertStringContainsString('printPatientBilling($pid, ' . self::GUARD . ');', $staff);
    }
}
