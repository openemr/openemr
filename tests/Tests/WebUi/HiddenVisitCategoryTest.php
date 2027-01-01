<?php

/**
 * The encounter form saves when its Visit Category field is hidden.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

use function Symfony\Component\String\u;

final class HiddenVisitCategoryTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const SHOW = 'Show Visit Category option on Encounters';
    private const DEFAULT = 'Default Visit Category';
    private const OFFICE_VISIT = '5';
    private const ESTABLISHED_PATIENT = '9';
    private const NEW_PATIENT = '10';

    private ?Client $admin = null;

    /** @var array<string, string> the settings to put back, by label */
    private array $before = [];

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null && $this->before !== []) {
            $this->saveSettings($this->admin, $this->before);
        }
    }

    public function testEncounterSavesWhenTheVisitCategoryIsHidden(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->admin = $admin;
        $pid = $this->addPatient($admin, $token);

        $this->before = $this->saveSettings($admin, [self::SHOW => 'hide_both', self::DEFAULT => self::NEW_PATIENT]);
        $encounter = $this->save($admin, $token, ['mode' => 'new']);
        $id = $this->encounterFormId($admin, $token, $pid, $encounter);
        self::assertSame(self::NEW_PATIENT, $this->category($admin, $id), 'a new encounter gets the default category');

        $this->saveSettings($admin, [self::DEFAULT => self::ESTABLISHED_PATIENT]);
        $this->save($admin, $token, ['mode' => 'update', 'id' => $id]);
        self::assertSame(self::NEW_PATIENT, $this->category($admin, $id), 'an edit keeps the saved category');

        $followup = $this->save($admin, $token, ['mode' => 'new', 'parent_enc_id' => $id]);
        $followupId = $this->encounterFormId($admin, $token, $pid, $followup);
        self::assertSame(self::NEW_PATIENT, $this->category($admin, $followupId), 'a follow-up gets the category of its parent');

        $this->saveSettings($admin, [self::DEFAULT => '_blank']);
        $other = $this->save($admin, $token, ['mode' => 'new']);
        $otherId = $this->encounterFormId($admin, $token, $pid, $other);
        self::assertSame(self::OFFICE_VISIT, $this->category($admin, $otherId), 'without a default it is an office visit');
    }

    /**
     * Posts the encounter form without a chosen category, as the browser does when the field is hidden.
     *
     * @param array<string, string> $fields
     * @return string the encounter number, or an empty string after an edit
     */
    private function save(Client $admin, string $token, array $fields): string
    {
        $body = (string)$admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => $fields + [
            'csrf_token_form' => $token,
            'form_date' => '2026-12-01',
            'form_sensitivity' => 'normal',
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '',
            'reason' => 'Fixture hidden category encounter',
        ]])->getBody();
        self::assertStringContainsString('setPatientEncounter(', $body, 'the encounter is saved');
        $encounter = u($body)->match('/setEncounter\([^,]+,\s*"?(\d+)"?/')[1] ?? '';
        self::assertIsString($encounter);
        return $encounter;
    }

    /**
     * Reads the category that the encounter form has selected.
     */
    private function category(Client $admin, string $id): ?string
    {
        $form = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/view_form.php', [
            'query' => ['formname' => 'newpatient', 'id' => $id],
        ])->getBody();
        return (new Crawler($form))->filterXPath('//select[@name="pc_catid"]/option[@selected]')->attr('value');
    }

    /**
     * Saves the administration form with these choices, all else as it was.
     *
     * @param array<string, string> $choices by label
     * @return array<string, string> the choices before
     */
    private function saveSettings(Client $admin, array $choices): array
    {
        $url = $this->baseUrl . '/interface/super/edit_globals.php';
        $page = new Crawler((string)$admin->get($url)->getBody(), $url);
        $form = $page->selectButton('form_save')->form();
        $before = [];
        foreach ($choices as $label => $choice) {
            $name = $page->filterXPath(
                '//div[contains(@class, "form-group")][div[normalize-space(.) = "' . $label . '"]]//select'
            )->attr('name');
            self::assertIsString($name);
            $field = $form->get($name);
            self::assertInstanceOf(ChoiceFormField::class, $field);
            $value = $field->getValue();
            self::assertIsString($value);
            $before[$label] = $value;
            $field->select($choice);
        }
        $saved = $admin->post($url, ['form_params' => $form->getPhpValues()]);
        self::assertSame(200, $saved->getStatusCode());
        return $before;
    }
}
