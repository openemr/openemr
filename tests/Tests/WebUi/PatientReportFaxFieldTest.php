<?php

/**
 * With the fax module on, the patient report form always posts a "fax" field. The report must not
 * read it as an encounter form. Setup is HTTP-only (see tests/Tests/WebUi/README.md).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PatientReportFaxFieldTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    /**
     * @return array<string, array{string, string, string}> the posted pdf and fax fields, and a pattern for the whole response
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function outputs(): array
    {
        return [
            'on screen' => ['0', '0', '~</html>\s*\z~'],
            'PDF' => ['1', '0', '~\A%PDF-~'],
            // The page answers a fax with the path of the PDF it saved for the module to send.
            'fax' => ['0', '1', '~\A\S+\.pdf\z~'],
        ];
    }

    #[DataProvider('outputs')]
    public function testReportRendersWhenTheFormPostsTheFaxField(string $pdf, string $fax, string $expected): void
    {
        [$http, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($http, $token);
        $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid,
            'csrf_token_form' => $token,
        ]]);

        $report = $http->post($this->baseUrl . '/interface/patient_file/report/custom_report.php', ['form_params' => [
            'include_demographics' => 'demographics',
            'pdf' => $pdf,
            'fax' => $fax,
        ]]);

        self::assertSame(200, $report->getStatusCode());
        self::assertMatchesRegularExpression($expected, (string)$report->getBody());
    }
}
