<?php

/**
 * The appointment dialog opens, saves and reopens an appointment the same way with the New
 * Appointment Dialog setting off (the previous dialog) and on (the redesigned one).
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin changes the setting on the
 * administration page and adds a patient. The setting is put back afterwards and the appointment
 * is deleted; the patient stays, because one can't be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use DateTimeZone;
use GuzzleHttp\Client;
use Lcobucci\Clock\SystemClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

final class AppointmentDialogTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const CALENDAR = '/interface/main/calendar/index.php';
    private const DIALOG = '/interface/main/calendar/add_edit_event.php';
    /** The pages outside the calendar that open the dialog. */
    private const OPENERS = [
        '/interface/patient_tracker/patient_tracker.php',
        '/interface/reports/appointments_report.php',
        '/interface/patient_file/summary/demographics.php',
        '/interface/main/messages/messages.php',
    ];
    private const GLOBALS = '/interface/super/edit_globals.php';

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dialogProvider(): array
    {
        return ['previous dialog' => [false], 'redesigned dialog' => [true]];
    }

    #[Test]
    #[DataProvider('dialogProvider')]
    public function anAppointmentIsAddedReopenedAndDeleted(bool $redesigned): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $before = $this->redesignSetting($admin)->hasValue();
        $date = (new SystemClock(new DateTimeZone(date_default_timezone_get())))->now()->modify('+60 days')->format('Ymd');
        $slot = 'date=' . $date . '&startampm=1&starttimeh=10&starttimem=0';
        $eid = null;
        $form = null;
        try {
            $this->setRedesign($admin, $redesigned);
            foreach (['', '&prov=true'] as $tab) {
                $new = $this->dialog($admin, $slot . $tab);
                self::assertSame($redesigned, $new->filterXPath('//body[contains(@class, "appointment-redesign")]')->count() === 1, 'the setting picks the dialog');
                self::assertCount(1, $new->filterXPath('//select[@name="form_category"]'));
            }

            foreach (self::OPENERS as $page) {
                $opener = $admin->get($this->baseUrl . $page);
                self::assertSame(200, $opener->getStatusCode(), $page);
                self::assertStringContainsString('const newAppointmentDialog = ' . ($redesigned ? 'true' : 'false') . ';', (string)$opener->getBody(), $page);
            }

            $title = 'Fixture visit ' . self::letters();
            $form = $this->dialog($admin, $slot)->filterXPath('//form[@id="theform"]')->form();
            $saved = $admin->post($this->baseUrl . self::DIALOG . '?eid=0', ['form_params' => array_replace($form->getPhpValues(), [
                'csrf_token_form' => $token,
                'form_action' => 'save',
                'form_pid' => $pid,
                'form_category' => '5',
                'form_title' => $title,
                'form_duration' => '15',
                'form_comments' => 'Kept by both dialogs',
            ])]);
            self::assertSame(200, $saved->getStatusCode());
            self::assertStringContainsString('dlgclose()', (string)$saved->getBody(), 'the save closes the dialog');

            $eid = $this->findAppointment($admin, $date, $pid);
            self::assertIsString($eid, 'the calendar shows the appointment');
            $reopened = $this->dialog($admin, 'eid=' . $eid);
            $values = $reopened->filterXPath('//form[@id="theform"]')->form()->getPhpValues();
            self::assertSame($pid, $values['form_pid'] ?? null);
            self::assertSame($title, $values['form_title'] ?? null);
            self::assertSame('5', $values['form_category'] ?? null);
            self::assertSame('0', $values['form_allday'] ?? null);
            foreach (['form_date', 'form_hour', 'form_minute'] as $field) {
                self::assertSame($form->getPhpValues()[$field] ?? null, $values[$field] ?? null, $field);
            }
            self::assertSame('Kept by both dialogs', $values['form_comments'] ?? null);

            self::assertSame(403, $this->postDelete($admin, $eid, $values, '')->getStatusCode(), 'a delete without the token is refused');
            self::assertSame($eid, $this->findAppointment($admin, $date, $pid), 'the refused delete leaves the appointment');
            self::assertSame(200, $this->postDelete($admin, $eid, $values, $token)->getStatusCode());
            self::assertNull($this->findAppointment($admin, $date, $pid), 'the appointment is deleted');
            $eid = null;
        } finally {
            try {
                if ($eid !== null && $form !== null) {
                    self::assertSame(200, $this->postDelete($admin, $eid, $form->getPhpValues(), $token)->getStatusCode());
                }
            } finally {
                $this->setRedesign($admin, $before);
            }
        }
    }

    /**
     * @param array<mixed> $values the dialog's form
     */
    private function postDelete(Client $admin, string $eid, array $values, string $token): ResponseInterface
    {
        return $admin->post($this->baseUrl . self::DIALOG . '?eid=' . $eid, ['form_params' => array_replace($values, [
            'csrf_token_form' => $token,
            'form_action' => 'delete',
            'recurr_affect' => '',
        ])]);
    }

    private function dialog(Client $http, string $query): Crawler
    {
        $response = $http->get($this->baseUrl . self::DIALOG . '?' . $query);
        self::assertSame(200, $response->getStatusCode());
        return new Crawler((string)$response->getBody(), $this->baseUrl . self::DIALOG);
    }

    /**
     * Saves the administration form with the dialog setting on or off, all else as it was.
     */
    private function setRedesign(Client $admin, bool $on): void
    {
        $was = $this->redesignSetting($admin);
        if ($was->hasValue() === $on) {
            return;
        }
        $page = $this->globalsPage($admin);
        $form = $page->selectButton('form_save')->form();
        $setting = $form->get($was->getName());
        self::assertInstanceOf(ChoiceFormField::class, $setting);
        $on ? $setting->tick() : $setting->untick();
        $saved = $admin->post($this->baseUrl . self::GLOBALS, ['form_params' => $form->getPhpValues()]);
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame($on, $this->redesignSetting($admin)->hasValue(), 'the setting is saved');
    }

    private function redesignSetting(Client $admin): ChoiceFormField
    {
        $page = $this->globalsPage($admin);
        $name = $page->filterXPath(
            '//div[contains(@class, "form-group")][div[normalize-space(.) = "New Appointment Dialog"]]//input[@type="checkbox"]'
        )->attr('name');
        self::assertIsString($name);
        $setting = $page->selectButton('form_save')->form()->get($name);
        self::assertInstanceOf(ChoiceFormField::class, $setting);
        return $setting;
    }

    private function globalsPage(Client $admin): Crawler
    {
        $page = $admin->get($this->baseUrl . self::GLOBALS);
        self::assertSame(200, $page->getStatusCode());
        return new Crawler((string)$page->getBody(), $this->baseUrl . self::GLOBALS);
    }

    /**
     * Reads the id of the patient's appointment from the calendar's day view.
     */
    private function findAppointment(Client $admin, string $date, string $pid): ?string
    {
        $day = $admin->get($this->baseUrl . self::CALENDAR, ['query' => [
            'module' => 'PostCalendar', 'func' => 'view', 'tplview' => 'default', 'viewtype' => 'day', 'Date' => $date,
        ]]);
        self::assertSame(200, $day->getStatusCode());
        $event = (new Crawler((string)$day->getBody()))->filterXPath('//div[@data-eid][.//a[@data-pid="' . $pid . '"]]');
        return $event->count() === 0 ? null : $event->attr('data-eid');
    }
}
