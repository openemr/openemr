<?php

/**
 * Custom patient report lookups stay on the chart that is open.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CustomReportPatientScopeTest extends TestCase
{
    private string $source = '';

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 3) . '/interface/patient_file/report/custom_report.php';
        $source = file_get_contents($path);
        self::assertIsString($source);
        $this->source = $source;
    }

    #[Test]
    public function testIssueRowsRequireMedicationPermissionAndTheOpenChart(): void
    {
        $branch = $this->branch('str_starts_with((string) $key, "issue_")', '$first_issue');
        self::assertStringContainsString('!$auth_med || $patientId <= 0', $branch);
        self::assertStringContainsString('lists.pid = ?', $branch);
        self::assertStringContainsString('lists.id = ?', $branch);
        self::assertStringContainsString('QueryUtils::querySingleRow(', $branch);
        self::assertStringNotContainsString('sqlQuery(', $branch);
    }

    #[Test]
    public function testDocumentsStayOnTheOpenChart(): void
    {
        $branch = $this->branch('if ($key == "documents")', '} elseif ($key == "procedures")');
        self::assertStringContainsString('$patientId <= 0 || !is_array($val)', $branch);
        self::assertStringContainsString('$d->get_foreign_id()', $branch);
        self::assertStringContainsString('$foreignId !== $patientId', $branch);
        self::assertStringContainsString('$d->is_deleted()', $branch);
        self::assertStringContainsString('!$d->can_access()', $branch);
        self::assertStringContainsString("retrieve_action((string) \$patientId", $branch);
    }

    #[Test]
    public function testProceduresAndFormsStayOnTheOpenChart(): void
    {
        $procedures = $this->branch('} elseif ($key == "procedures")', 'str_starts_with((string) $key, "issue_")');
        self::assertStringContainsString('$auth_med && $patientId > 0 && is_array($val)', $procedures);
        self::assertStringContainsString('`patient_id` = ?', $procedures);

        $forms = $this->branch('format: <formdirname_formid>', 'getFormNameByFormdirAndFormid');
        self::assertStringContainsString('$patientId > 0', $forms);
        self::assertStringContainsString('`pid` = ? AND `deleted` = 0', $forms);
    }

    #[Test]
    public function testSearchListIsLimitedToTheOpenChart(): void
    {
        $search = $this->branch('SELECT DISTINCT form_name, formdir FROM forms WHERE pid = ?', 'forms_to_search');
        self::assertStringContainsString('deleted = 0', $search);
        self::assertStringContainsString('$patientId > 0', $this->source);
        self::assertStringContainsString('Preg::isMatch(', $this->source);
    }

    private function branch(string $start, string $end): string
    {
        $from = strpos($this->source, $start);
        self::assertNotFalse($from, $start);
        $to = strpos($this->source, $end, $from + strlen($start));
        self::assertNotFalse($to, $end);

        return substr($this->source, $from, $to - $from);
    }
}
