<?php

/**
 * HTTP-only fixture for tests of encounter forms that ship unregistered. Use it with
 * SensitiveEncounterFixtureTrait, which signs in and sets the base URL. The forms stay registered.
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

use function Symfony\Component\String\u;

trait RegisteredFormFixtureTrait
{
    private const FORMS_ADMIN = '/interface/forms_admin/forms_admin.php';
    private const SUMMARY = '/interface/patient_file/encounter/forms.php';

    /**
     * Registers a form and installs its tables, as Forms Administration does, unless that is done.
     */
    private function registerForm(Client $admin, string $token, string $directory, string $name): void
    {
        $row = '/<span class=.text.>(\d+)<\/span>\s*<\/td>\s*<td>\s*' . preg_quote($name, '/') . '/';
        $page = (string)$admin->get($this->baseUrl . self::FORMS_ADMIN)->getBody();
        if (u($page)->match($row) === []) {
            $page = (string)$admin->get($this->baseUrl . self::FORMS_ADMIN, ['query' => [
                'method' => 'register', 'name' => $directory, 'csrf_token_form' => $token,
            ]])->getBody();
        }
        $id = u($page)->match($row)[1] ?? null;
        $this->assertIsString($id, $name . ' registered');
        if (str_contains($page, 'id=' . $id . '&method=install_db')) {
            $admin->get($this->baseUrl . self::FORMS_ADMIN, ['query' => [
                'id' => $id, 'method' => 'install_db', 'csrf_token_form' => $token,
            ]]);
        }
    }

    /**
     * Reads the id of admin's session encounter's form of this kind from the encounter page.
     */
    private function formId(Client $admin, string $form): string
    {
        $summary = (string)$admin->get($this->baseUrl . self::SUMMARY)->getBody();
        $id = u($summary)->match('/id="' . $form . '~(\d+)"/')[1] ?? null;
        $this->assertIsString($id, 'the encounter lists the ' . $form . ' form');
        return $id;
    }
}
