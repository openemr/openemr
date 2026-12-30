<?php

/**
 * The Eye Exam provider refresh must return each provider's own organization.
 * The patient and encounter are synthetic and cannot be removed through the UI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class EyeMagProviderAddressTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    public function testRefreshIncludesEachProvidersOrganizationAboveTheStreet(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $url = $this->baseUrl . '/interface/forms/eye_mag/save.php?mode=update';
        $data = ['action' => 'docs', 'pid' => $pid, 'encounter' => $encounter, 'form_id' => '0'];
        $providers = [];
        try {
            $providers['pcp'] = $this->addProvider($admin, $token, 'Primary Care', '1 Main St', '555-0101');
            $providers['rDOC'] = $this->addProvider($admin, $token, 'River & Hill', '2 Oak St', '555-0102');
            $response = $admin->post($url, ['form_params' => $data + $providers]);
            self::assertSame(200, $response->getStatusCode());
            $docs = Json::decode((string)$response->getBody());
            self::assertIsArray($docs);
            self::assertIsArray($docs['pcp'] ?? null);
            self::assertIsArray($docs['ref'] ?? null);
            self::assertSame('Primary Care<br />1 Main St<br />Example, OR  00001<br />', $docs['pcp']['address']);
            self::assertSame('River & Hill<br />2 Oak St<br />Example, OR  00001<br />', $docs['ref']['address']);
            self::assertSame('555-0101', $docs['pcp']['phone2'] ?? null);
            self::assertSame('555-0102', $docs['ref']['phonew2'] ?? null);

            // Changing only the referring provider must drop the prior organization.
            $providers['replacement'] = $this->addProvider($admin, $token, '', '3 Cedar St');
            $refresh = $admin->post($url, ['form_params' => $data + [
                'pcp' => $providers['pcp'],
                'rDOC' => $providers['replacement'],
            ]]);
            self::assertSame(200, $refresh->getStatusCode());
            $updated = Json::decode((string) $refresh->getBody());
            self::assertIsArray($updated);
            self::assertIsArray($updated['pcp'] ?? null);
            self::assertIsArray($updated['ref'] ?? null);
            self::assertSame($docs['pcp']['address'], $updated['pcp']['address']);
            self::assertSame('3 Cedar St<br />Example, OR  00001<br />', $updated['ref']['address']);
            self::assertSame('', $updated['ref']['phonew2'] ?? null);
        } finally {
            $admin->post($url, ['form_params' => $data + ['pcp' => '', 'rDOC' => '']]);
            foreach ($providers as $id) {
                $admin->post($this->baseUrl . '/interface/usergroup/addrbook_edit.php', ['form_params' => [
                    'csrf_token_form' => $token, 'userid' => $id, 'form_delete' => 'Delete',
                ]]);
            }
        }
    }

    private function addProvider(Client $admin, string $token, string $organization, string $street, string $phone2 = ''): string
    {
        $lastName = 'Fixture' . self::letters();
        $admin->post($this->baseUrl . '/interface/usergroup/addrbook_edit.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_save' => 'Save',
            'form_abook_type' => 'external_provider',
            'form_npi' => '1234567893',
            'form_fname' => 'Provider',
            'form_lname' => $lastName,
            'form_organization' => $organization,
            'form_street' => $street,
            'form_city' => 'Example',
            'form_state' => 'OR',
            'form_zip' => '00001',
            'form_phonew2' => $phone2,
        ]]);
        $list = $admin->post($this->baseUrl . '/interface/usergroup/addrbook_list.php', ['form_params' => [
            'csrf_token_form' => $token, 'form_lname' => $lastName, 'form_external' => '1',
        ]]);
        $row = (new Crawler((string)$list->getBody()))->filterXPath('//tr[contains(@class, "address_names")]');
        self::assertCount(1, $row);
        self::assertStringContainsString($lastName, $row->text());
        self::assertSame(1, Preg::match('/^doedclick_edit\(["\']?(\d+)["\']?\)$/', $row->attr('onclick') ?? '', $match));
        $providerId = $match[1] ?? null;
        self::assertIsString($providerId);
        return $providerId;
    }
}
