<?php

/**
 * The Fax/SMS module's setup pages for the clinic's shared accounts take the permission the Setup
 * Services menu entry takes. Setup is HTTP-only (see tests/Tests/WebUi/README.md).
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class FaxSmsMailSetupPageTest extends TestCase
{
    use ModuleFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const MODULE = '/interface/modules/custom_modules/oe-module-faxsms';
    private const MAIL_SETUP = self::MODULE . '/setup_email.php';
    private const SERVICES = self::MODULE . '/library/setup_services.php';
    private const TWILIO = '2';

    private bool $smsEnabled = false;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->smsEnabled) {
                [$admin] = $this->signIn('admin', 'pass');
                $this->chooseSmsVendor($admin, '0');
            }
        } finally {
            $this->disableEnabledModules();
        }
    }

    public function testFrontOfficeCannotOpenOrSaveTheMailSetup(): void
    {
        [, $http, $token] = $this->signInFrontOffice();

        $opened = $http->get($this->baseUrl . self::MAIL_SETUP);
        $saved = $http->post($this->baseUrl . self::MAIL_SETUP, ['form_params' => [
            'csrf_token_form' => $token,
            'smtp_host' => 'smtp.example.invalid',
        ]]);

        $this->assertRefused($opened, 403, 'smtp_password', 'opening the page');
        $this->assertRefused($saved, 403, 'smtp_password', 'saving the page');
    }

    public function testFrontOfficeCannotOpenOrSaveTheSharedSmsAccount(): void
    {
        [$admin, $http] = $this->signInFrontOffice();
        $this->chooseSmsVendor($admin, self::TWILIO);

        $setup = $this->baseUrl . self::MODULE . '/setup.php?type=sms';
        $this->assertShows($admin->get($setup), 'form_secret', 'admin opens the account');
        $this->assertRefused($http->get($setup), 403, 'form_secret', 'opening the account');

        $messages = (string)$http->get($this->baseUrl . self::MODULE . '/messageUI.php?type=sms')->getBody();
        $this->assertStringNotContainsString('doSetup(event)', $messages, 'no link to the account');
        $token = u($messages)->match('/csrfToken="([0-9a-f]+)"/')[1] ?? null;
        $this->assertIsString($token, 'the message screen has its token');
        $saved = $http->post($this->baseUrl . self::MODULE . '/index.php?_ACTION_COMMAND=saveSetup&type=sms', [
            'form_params' => ['csrf_token_form' => $token, 'username' => 'fixture'],
        ]);
        $this->assertRefused($saved, 403, 'Save Success', 'saving the account');
    }

    /**
     * @return array{Client, Client, string} admin's client, then the Front Office user's and its token
     */
    private function signInFrontOffice(): array
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $this->enableModule($admin, 'Fax SMS Email Voice Module', self::SERVICES);
        $username = $this->addUser($admin, $adminToken, 'Front Office');
        return [$admin, ...$this->signIn($username, self::CLINICIAN_PASSWORD)];
    }

    /**
     * Saves Setup Services with one SMS vendor for the whole clinic and every other service off.
     */
    private function chooseSmsVendor(Client $admin, string $vendor): void
    {
        $page = new Crawler((string)$admin->get($this->baseUrl . self::SERVICES)->getBody());
        $token = $page->filterXPath('//input[@name="csrf_token_form"]')->first()->attr('value');
        $this->smsEnabled = true;
        $response = $admin->post($this->baseUrl . self::SERVICES, ['form_params' => [
            'csrf_token_form' => $token,
            'form_save' => '1',
            'sms_vendor' => $vendor,
            'fax_vendor' => '0',
            'email_vendor' => '0',
            'voice_vendor' => '0',
        ]]);
        $this->assertSame(200, $response->getStatusCode(), 'Setup Services saved');
    }
}
