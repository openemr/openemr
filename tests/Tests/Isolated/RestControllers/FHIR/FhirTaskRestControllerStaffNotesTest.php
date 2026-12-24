<?php

/**
 * Which API clients the FHIR Task routes keep staff notes from: a partner client
 * limited to an address book entry and a patient's app don't get them, and a staff
 * client does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\FHIR;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\RestControllers\FHIR\FhirTaskRestController;
use OpenEMR\Services\FHIR\FhirTaskService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FhirTaskRestControllerStaffNotesTest extends TestCase
{
    private const ADDRESS_BOOK_ENTRY = '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b60';

    /** A partner client is held to its address book entry's Tasks and gets no staff notes. */
    #[Test]
    public function aPartnerClientGetsNoStaffNotes(): void
    {
        $service = $this->createMock(FhirTaskService::class);
        $service->expects(self::once())->method('restrictToOwner')->with(self::ADDRESS_BOOK_ENTRY);
        $service->expects(self::once())->method('withoutStaffNotes');

        new FhirTaskRestController($this->request(self::ADDRESS_BOOK_ENTRY, false), new OEGlobalsBag(), $service);
    }

    /** A patient's app gets no staff notes. */
    #[Test]
    public function aPatientsAppGetsNoStaffNotes(): void
    {
        $service = $this->createMock(FhirTaskService::class);
        $service->expects(self::never())->method('restrictToOwner');
        $service->expects(self::once())->method('withoutStaffNotes');

        new FhirTaskRestController($this->request(null, true), new OEGlobalsBag(), $service);
    }

    /** A staff client still gets staff notes, and sees every Task its permissions allow. */
    #[Test]
    public function aStaffClientStillGetsStaffNotes(): void
    {
        $service = $this->createMock(FhirTaskService::class);
        $service->expects(self::never())->method('restrictToOwner');
        $service->expects(self::never())->method('withoutStaffNotes');

        new FhirTaskRestController($this->request(null, false), new OEGlobalsBag(), $service);
    }

    /** A request from a client limited, or not, to an address book entry, and from a patient's app or not. */
    private function request(?string $addressBookUuid, bool $isPatient): HttpRestRequest
    {
        $request = $this->createMock(HttpRestRequest::class);
        $request->method('getClientAddressBookUuid')->willReturn($addressBookUuid);
        $request->method('isPatientRequest')->willReturn($isPatient);
        return $request;
    }
}
