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
    #[TestWith(['10081'])]
    #[TestWith(['-15'])]
    #[TestWith(['2.5'])]
    public function testInvalidTimedDurationIsRejectedBeforeTheDialogCloses(string $duration): void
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
            self::assertSame(400, $response->getStatusCode(), $action);
            self::assertStringNotContainsString('dlgclose()', (string) $response->getBody());
        }
    }
}
