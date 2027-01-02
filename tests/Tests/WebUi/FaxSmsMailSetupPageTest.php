<?php

/**
 * The Fax/SMS module's Patient Reminder Setup page takes the permission its menu entry takes.
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\TestCase;

final class FaxSmsMailSetupPageTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const PAGE = '/interface/modules/custom_modules/oe-module-faxsms/setup_email.php';

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    public function testFrontOfficeCannotOpenOrSaveThePage(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $username = $this->addUser($admin, $adminToken, 'Front Office');
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $opened = $http->get($this->baseUrl . self::PAGE);
        $saved = $http->post($this->baseUrl . self::PAGE, ['form_params' => [
            'csrf_token_form' => $token,
            'smtp_host' => 'smtp.example.invalid',
        ]]);

        $this->assertRefused($opened, 403, 'smtp_password', 'opening the page');
        $this->assertRefused($saved, 403, 'smtp_password', 'saving the page');
    }
}
