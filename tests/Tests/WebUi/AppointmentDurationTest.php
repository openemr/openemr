<?php

/**
 * Verify duration validation through the appointment editor's save and duplicate actions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AppointmentDurationTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    #[TestWith([''])]
    #[TestWith(['9223372036854775807'])]
    #[TestWith(['2.0000000000000001'])]
    #[TestWith(['-15'])]
    #[TestWith(['2.5'])]
    #[TestWith(['11520', 200])] // Eight days, as supported by the Appointment API.
    #[TestWith(['60125', 200])] // End hour exceeds the range of SQL TIME.
    #[TestWith(['59', 400, '75'])]
    #[TestWith(['59', 200, '59'])]
    public function testTimedDurationOnSaveAndDuplicate(string $duration, int $expectedStatus = 400, string $minute = '00'): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $url = $this->baseUrl . '/interface/main/calendar/add_edit_event.php';
        $editor = $admin->get($url);
        self::assertSame(200, $editor->getStatusCode());
        $form = (new Crawler((string) $editor->getBody(), $url))->filterXPath('//form[@id="theform"]')->form();
        $fields = $form->getPhpValues();
        $fields['form_pid'] = $pid;
        $fields['form_category'] = '5'; // Office Visit
        $fields['form_allday'] = '0';
        $fields['form_duration'] = $duration;
        $fields['form_hour'] = '10';
        $fields['form_minute'] = $minute;

        foreach (['save', 'duplicate'] as $action) {
            $fields['form_action'] = $action;
            $response = $admin->post($form->getUri(), ['form_params' => $fields]);
            self::assertSame($expectedStatus, $response->getStatusCode(), $action);
            self::assertSame($expectedStatus === 200, str_contains((string) $response->getBody(), 'dlgclose()'), $action);
        }
    }

    public function testReportKeepsProviderBusyAfterWrappedEndTime(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $url = $this->baseUrl . '/interface/main/calendar/add_edit_event.php';
        $editor = $admin->get($url);
        $form = (new Crawler((string) $editor->getBody(), $url))->filterXPath('//form[@id="theform"]')->form();
        $fields = $form->getPhpValues();
        $fields['form_pid'] = $pid;
        $fields['form_category'] = '5';
        $fields['form_allday'] = '0';
        $fields['form_action'] = 'save';
        $fields['form_date'] = '2035-04-11';
        $fields['form_ampm'] = '1';
        $fields['form_minute'] = '00';

        // A genuine gap before 09:00, followed by a 35-day appointment and two overlapping visits.
        foreach ([8 => 30, 9 => 50400, 10 => 30, 11 => 30] as $hour => $duration) {
            $fields['form_hour'] = (string) $hour;
            $fields['form_duration'] = (string) $duration;
            $result = $admin->post($form->getUri(), ['form_params' => $fields]);
            self::assertStringContainsString('dlgclose()', (string) $result->getBody());
        }

        $report = $admin->post($this->baseUrl . '/interface/reports/appointments_report.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_refresh' => 'true',
            'form_from_date' => $fields['form_date'],
            'form_to_date' => $fields['form_date'],
            'form_show_available' => '1',
        ]]);
        self::assertSame(200, $report->getStatusCode());
        $rows = (new Crawler((string) $report->getBody()))->filterXPath('//div[@id="report_results"]//tbody/tr[td[contains(., "Available")]]');
        self::assertCount(2, $rows);
        self::assertStringContainsString('8:30', $rows->eq(0)->text());
        self::assertStringContainsString('8:45', $rows->eq(1)->text());
    }
}
