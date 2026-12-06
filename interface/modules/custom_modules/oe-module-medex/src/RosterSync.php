<?php

/**
 * MedEx Onboarding - send the provider and facility directory to MedEx.
 *
 * Only the information MedEx needs to offer a provider or facility for scheduling is sent
 * (names, NPI, address, phone). No patient data, no clinical data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

use OpenEMR\Common\Database\QueryUtils;

final readonly class RosterSync
{
    public function __construct(private Client $client)
    {
    }

    /** @return array<string,mixed> */
    public function send(Credentials $credentials): array
    {
        $providers = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT `id`, `fname`, `lname`, `npi` FROM `users`
              WHERE `active` = 1 AND `authorized` = 1 AND `username` <> '' AND COALESCE(`fname`, '') <> ''
              ORDER BY `lname`, `fname`"
        );
        foreach ($rows as $row) {
            $id = $row['id'] ?? '';
            $fname = $row['fname'] ?? '';
            $lname = $row['lname'] ?? '';
            $npi = $row['npi'] ?? '';
            $providers[] = [
                'id' => is_scalar($id) ? (string) $id : '',
                'fname' => is_scalar($fname) ? (string) $fname : '',
                'lname' => is_scalar($lname) ? (string) $lname : '',
                'npi' => is_scalar($npi) ? (string) $npi : '',
            ];
        }

        $facilities = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT `id`, `name`, `street`, `city`, `postal_code`, `phone` FROM `facility`
              WHERE `service_location` = 1 AND `inactive` = 0 AND LOWER(`name`) <> 'your clinic name here'
              ORDER BY `name`"
        );
        foreach ($rows as $row) {
            $id = $row['id'] ?? '';
            $name = $row['name'] ?? '';
            $street = $row['street'] ?? '';
            $city = $row['city'] ?? '';
            $postcode = $row['postal_code'] ?? '';
            $phone = $row['phone'] ?? '';
            $facilities[] = [
                'id' => is_scalar($id) ? (string) $id : '',
                'name' => is_scalar($name) ? (string) $name : '',
                'street' => is_scalar($street) ? (string) $street : '',
                'city' => is_scalar($city) ? (string) $city : '',
                'postcode' => is_scalar($postcode) ? (string) $postcode : '',
                'phone' => is_scalar($phone) ? (string) $phone : '',
            ];
        }

        return $this->client->post('onboarding_roster', $credentials->authFields() + [
            'providers_json' => json_encode($providers, JSON_THROW_ON_ERROR),
            'facilities_json' => json_encode($facilities, JSON_THROW_ON_ERROR),
        ]);
    }
}
