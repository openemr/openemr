<?php

/**
 * A current FHIR address is not replaced by a later-listed expired one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Services\FHIR\FhirPatientService;
use OpenEMR\Services\FHIR\FhirPractitionerService;
use OpenEMR\Services\FHIR\Organization\FhirOrganizationFacilityService;
use OpenEMR\Services\FHIR\Serialization\FhirOrganizationSerializer;
use OpenEMR\Services\FHIR\Serialization\FhirPatientSerializer;
use OpenEMR\Services\FHIR\Serialization\FhirPractitionerSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FhirActiveAddressSelectionTest extends TestCase
{
    /**
     * @return array<string, mixed>
     *
     * @codeCoverageIgnore Only the data provider calls this.
     */
    private static function address(string $city, ?string $start = null, ?string $end = null): array
    {
        $address = ['line' => ['100 Main St'], 'city' => $city, 'state' => 'WI', 'postalCode' => '54301'];
        if ($start !== null) {
            $address['period'] = $end === null ? ['start' => $start] : ['start' => $start, 'end' => $end];
        }
        return $address;
    }

    /**
     * @return array<string, array{string, list<array<string, mixed>>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cases(): array
    {
        $first = self::address('Madison', '2015-01-01', '2018-01-01');
        $second = self::address('Milwaukee', '2018-01-01', '2022-01-01');
        $current = self::address('Green Bay', '2022-01-01');
        $undated = self::address('Appleton');

        $orders = [
            'expired, current, expired' => [[$first, $current, $second], 'Green Bay'],
            'current first' => [[$current, $first, $second], 'Green Bay'],
            'current last' => [[$first, $second, $current], 'Green Bay'],
            'only expired' => [[$first, $second], 'Milwaukee'],
        ];
        $cases = [];
        foreach (['Patient', 'Practitioner', 'Organization'] as $resource) {
            foreach ($orders as $name => [$addresses, $city]) {
                $cases["$resource: $name"] = [$resource, $addresses, $city];
            }
        }
        // Practitioner and facility mapping already treat an address without a period as current.
        $cases['Practitioner: expired, undated, expired'] = ['Practitioner', [$first, $undated, $second], 'Appleton'];
        $cases['Organization: expired, undated, expired'] = ['Organization', [$first, $undated, $second], 'Appleton'];
        return $cases;
    }

    /** @param list<array<string, mixed>> $addresses */
    #[DataProvider('cases')]
    public function testSelectsActiveAddress(string $resource, array $addresses, string $city): void
    {
        $json = ['resourceType' => $resource, 'id' => '11111111-2222-3333-4444-555555555555', 'address' => $addresses];
        $data = match ($resource) {
            'Patient' => (new ReflectionClass(FhirPatientService::class))->newInstanceWithoutConstructor()
                ->parseFhirResource(FhirPatientSerializer::deserialize($json)),
            'Practitioner' => (new ReflectionClass(FhirPractitionerService::class))->newInstanceWithoutConstructor()
                ->parseFhirResource(FhirPractitionerSerializer::deserialize($json)),
            default => (new ReflectionClass(FhirOrganizationFacilityService::class))->newInstanceWithoutConstructor()
                ->parseFhirResource(FhirOrganizationSerializer::deserialize($json)),
        };

        $this->assertSame($city, $data['city'] ?? null);
    }
}
