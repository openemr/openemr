<?php

/**
 * The SOAP, Review Of Systems, Prior Authorization and Pain Map forms copy every posted field onto
 * the form they save. A save still changes only the open patient's own form, whatever id or
 * patient the other fields name.
 *
 * EncounterFormPageAccessTest covers the permissions of these forms' pages. Setup is HTTP-only (see
 * tests/Tests/WebUi/README.md).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

final class ControllerFormSaveTest extends TestCase
{
    use RegisteredFormFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const FORMS = '/interface/forms/';

    /** A pain map with one mark, the way clickmap.js posts it. Its script leaves the apostrophe as it is. */
    private const PAIN_MAP = "10^20^1^Moderate%3A%20patient's%20knee}";

    private static bool $registered = false;

    protected function setUp(): void
    {
        $this->requireWebserver();
        if (!self::$registered) {
            [$admin, $token] = $this->signIn('admin', 'pass');
            $this->registerForm($admin, $token, 'prior_auth', 'Prior Authorization');
            $this->registerForm($admin, $token, 'painmap', 'Graphic Pain Map');
            self::$registered = true;
        }
    }

    /**
     * @return array<string, array{string, string, string, string}> form, field, its first value and a change
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function controllerForms(): array
    {
        return [
            'SOAP' => ['soap', 'subjective', 'Fixture first text', 'Fixture changed text'],
            'Review Of Systems' => ['ros', 'weight_change', 'YES', 'NO'],
            'Prior Authorization' => ['prior_auth', 'comments', 'Fixture first text', 'Fixture changed text'],
            'Pain Map' => ['painmap', 'data', '10^20^1^Fixture%20first}', '30^40^1^Fixture%20change}'],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    private function save(Client $http, string $token, string $form, array $fields): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FORMS . $form . '/save.php', [
            'form_params' => $fields + ['csrf_token_form' => $token, 'process' => 'true'],
        ]);
    }

    private function view(Client $http, string $form, string $id): Crawler
    {
        $page = $http->get($this->baseUrl . self::FORMS . $form . '/view.php', ['query' => ['id' => $id]]);
        $this->assertSame(200, $page->getStatusCode(), $form . '/view.php');
        return new Crawler((string)$page->getBody());
    }

    /**
     * The value the form's page shows in this field, as the browser would read it.
     */
    private function shown(Crawler $page, string $field): ?string
    {
        $input = $page->filterXPath(sprintf('//textarea[@name="%1$s"] | //input[@name="%1$s" and (@checked or @type="hidden")]', $field));
        $this->assertCount(1, $input, $field . ' shown');
        return $input->nodeName() === 'textarea' ? $input->text() : $input->attr('value');
    }

    private function assertHolds(Client $http, string $form, string $id, string $field, string $value, string $what): void
    {
        $page = $this->view($http, $form, $id);
        if ($form === 'painmap') {
            // The page's script puts the marks on the picture.
            $this->assertStringContainsString('var data = ' . Json::encode($value) . ';', $page->html(), $what);
            return;
        }
        $this->assertSame($value, $this->shown($page, $field), $what);
    }

    #[Test]
    #[DataProvider('controllerForms')]
    public function aSaveChangesOnlyTheOpenPatientsForm(string $form, string $field, string $first, string $change): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $this->assertSame(200, $this->save($admin, $token, $form, [$field => $first, 'id' => '', 'pid' => $owner])->getStatusCode(), 'the form is added');
        $id = $this->formId($admin, $form);
        $this->assertHolds($admin, $form, $id, $field, $first, 'the form keeps its value');

        $other = $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $this->assertSame(200, $this->save($admin, $token, $form, [$field => $first, 'id' => '', 'pid' => $other])->getStatusCode(), "the other patient's form is added");
        $own = $this->formId($admin, $form);
        $this->assertSame(404, $this->save($admin, $token, $form, [$field => $change, 'id' => $id])->getStatusCode(), 'the form of another patient');
        // A posted name sets the field it names without regard to case or punctuation.
        foreach (['ID', 'i-d'] as $name) {
            foreach (['', $own] as $checked) {
                $stray = $this->save($admin, $token, $form, [$field => $change, 'id' => $checked, $name => $id, 'pid' => $other]);
                $this->assertSame(404, $stray->getStatusCode(), sprintf('%s beside the id "%s"', $name, $checked));
            }
        }
        $this->assertSame(404, $this->save($admin, $token, $form, [$field => $change, 'id' => '0' . $id])->getStatusCode(), 'a malformed id');

        $this->openEncounter($admin, $token, $owner, $encounter);
        $this->assertHolds($admin, $form, $id, $field, $first, 'the form is unchanged');
        $this->assertSame(200, $this->save($admin, $token, $form, [$field => $change, 'id' => $id, 'pid' => $other])->getStatusCode(), 'the form is changed');
        $this->assertHolds($admin, $form, $id, $field, $change, 'the change is saved');
        $this->assertSame($owner, $this->shown($this->view($admin, $form, $id), 'pid'), 'the form stays with its patient');
    }

    #[Test]
    public function aPainMapOpensWithItsNotesAndSavesWithTheFormsToken(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $this->assertSame(200, $this->save($admin, $token, 'painmap', ['data' => self::PAIN_MAP, 'id' => ''])->getStatusCode(), 'the pain map is added');
        $id = $this->formId($admin, 'painmap');
        $this->assertHolds($admin, 'painmap', $id, 'data', self::PAIN_MAP, 'an apostrophe stays inside the script');
        $this->assertSame($token, $this->shown($this->view($admin, 'painmap', $id), 'csrf_token_form'), 'the form posts the token');

        $this->save($admin, '', 'painmap', ['data' => '30^40^1^Fixture%20stray}', 'id' => $id]);
        $this->assertHolds($admin, 'painmap', $id, 'data', self::PAIN_MAP, 'the pain map is unchanged');
    }
}
