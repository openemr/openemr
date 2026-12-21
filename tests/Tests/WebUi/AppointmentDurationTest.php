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
    public function testTimedDurationOnSaveAndDuplicate(string $duration, int $expectedStatus = 400): void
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

        foreach (['save', 'duplicate'] as $action) {
            $fields['form_action'] = $action;
            $response = $admin->post($form->getUri(), ['form_params' => $fields]);
            self::assertSame($expectedStatus, $response->getStatusCode(), $action);
            self::assertSame($expectedStatus === 200, str_contains((string) $response->getBody(), 'dlgclose()'), $action);
        }
    }
}
