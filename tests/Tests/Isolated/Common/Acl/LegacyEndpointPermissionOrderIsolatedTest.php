<?php

/**
 * Source check over legacy page and AJAX entry points: each one runs its permission check
 * before it reads or writes patient, clinical rule, list or report data.
 *
 * The scripts are procedural and need a session and a database to run, so this test reads
 * their tokens instead: the first permission check (an AclMain::aclCheckCore() call, or the
 * list item add policy) must come before the first data call, and the script must end the
 * request through AccessDeniedHelper when the check fails. The WebUi suite
 * (tests/Tests/WebUi/LegacyEndpointPermissionTest.php) covers the same entry points over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Acl;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class LegacyEndpointPermissionOrderIsolatedTest extends TestCase
{
    /**
     * Calls that read or write data the permission check protects.
     */
    private const DATA_CALL = '/^(sql[A-Z]\w*|getPatient\w*|fetchRecords|fetchAppointments|getX12Partner'
        . '|processAmcCall|set_rule_activity_patient|set_plan_activity_patient|update_reminders_batch_method'
        . '|bookmarkReportDatabase|getStatusReportDatabase|birthdayAlertResponse|file_put_contents'
        . '|test_rules_clinic_batch_method|listGroups)$/';

    /**
     * Calls that are the permission check.
     */
    private const PERMISSION_CALL = '/^(aclCheckCore|allows)$/';

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function entryPointProvider(): array
    {
        return [
            'calendar patient finder popup' => ['interface/main/calendar/find_patient_popup.php'],
            'multiple patient finder' => ['interface/main/finder/multi_patients_finder.php'],
            'multiple patient finder ajax' => ['interface/main/finder/multi_patients_finder_ajax.php'],
            'document patient picker' => ['library/ajax/document_helpers.php'],
            'clinical rule setting' => ['library/ajax/rule_setting.php'],
            'clinical plan setting' => ['library/ajax/plan_setting.php'],
            'AMC item' => ['library/ajax/amc_misc_data.php'],
            'list item add' => ['library/ajax/addlistitem.php'],
            'patient reminder batch' => ['library/ajax/execute_pat_reminder.php'],
            'report id' => ['library/ajax/collect_new_report_id.php'],
            'report status' => ['library/ajax/status_report.php'],
            'birthday alert' => ['library/ajax/turnoff_birthday_alert.php'],
            'eligibility 270 batch' => ['interface/billing/edi_270.php'],
            'eligibility 271 upload' => ['interface/billing/edi_271.php'],
            'encounter coding' => ['interface/patient_file/encounter/diagnosis.php'],
            'encounter superbill codes' => ['interface/patient_file/encounter/superbill_codes.php'],
            'encounter cash receipt' => ['interface/patient_file/encounter/cash_receipt.php'],
            'encounter copay list' => ['interface/patient_file/encounter/copay.php'],
            'CAMOS prescription print' => ['interface/forms/CAMOS/rx_print.php'],
            'flow board' => ['interface/patient_tracker/patient_tracker.php'],
            'clinical report run' => ['library/ajax/execute_cdr_report.php'],
            'portal template patient groups' => ['portal/lib/patient_groups.php'],
            'portal template manager' => ['portal/import_template_ui.php'],
            'therapy groups' => ['interface/therapy_groups/index.php'],
        ];
    }

    #[Test]
    #[DataProvider('entryPointProvider')]
    public function thePermissionCheckComesBeforeTheFirstDataCall(string $path): void
    {
        $calls = self::calls($path);

        $permission = self::firstMatching($calls, self::PERMISSION_CALL);
        $data = self::firstMatching($calls, self::DATA_CALL);

        $this->assertNotNull($permission, $path . ' has a permission check');
        $this->assertNotNull($data, $path . ' has a data call');
        $this->assertLessThan(
            $data['line'],
            $permission['line'],
            sprintf('%s checks permission (line %d) before %s() (line %d)', $path, $permission['line'], $data['name'], $data['line']),
        );
    }

    #[Test]
    #[DataProvider('entryPointProvider')]
    public function aFailedPermissionCheckEndsTheRequest(string $path): void
    {
        $calls = self::calls($path);

        $this->assertNotNull(self::firstMatching($calls, '/^(deny|denyWithTemplate)$/'), $path . ' denies through AccessDeniedHelper');
    }

    /**
     * Function and method calls in the file, in source order.
     *
     * @return list<array{name: string, line: int}>
     */
    private static function calls(string $path): array
    {
        $source = file_get_contents(__DIR__ . '/../../../../../' . $path);
        self::assertIsString($source, $path . ' is readable');

        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn(\PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $calls = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(T_STRING) && ($tokens[$i + 1] ?? null)?->text === '(') {
                $previous = $tokens[$i - 1] ?? null;
                if ($previous !== null && $previous->is([T_FUNCTION, T_NEW])) {
                    continue;
                }
                $calls[] = ['name' => $token->text, 'line' => $token->line];
            }
        }
        return $calls;
    }

    /**
     * @param list<array{name: string, line: int}> $calls
     * @return array{name: string, line: int}|null
     */
    private static function firstMatching(array $calls, string $pattern): ?array
    {
        foreach ($calls as $call) {
            if (preg_match($pattern, $call['name']) === 1) {
                return $call;
            }
        }
        return null;
    }
}
