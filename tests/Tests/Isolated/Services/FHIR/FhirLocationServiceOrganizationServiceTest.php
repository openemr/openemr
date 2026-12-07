<?php

/**
 * FhirLocationService hands back the organization service it was given.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Services\FHIR\FhirLocationService;
use OpenEMR\Services\FHIR\FhirOrganizationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FhirLocationServiceOrganizationServiceTest extends TestCase
{
    public function testGetOrganizationServiceReturnsTheServiceThatWasSet(): void
    {
        // The constructor backfills UUIDs in the database, so skip it.
        $service = (new ReflectionClass(FhirLocationService::class))->newInstanceWithoutConstructor();
        $organizationService = $this->createMock(FhirOrganizationService::class);

        $service->setOrganizationService($organizationService);

        $this->assertSame($organizationService, $service->getOrganizationService());
    }
}
