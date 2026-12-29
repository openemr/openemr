<?php

/**
 * Service marked as outside the patient compartment, for the fail-closed tests
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\INonPatientCompartmentResourceService;

/**
 * @internal Test fixture — extends FhirServiceBase and opts out via the non-patient-compartment marker.
 *
 * @codeCoverageIgnore Test fixture — not production code.
 */
final class FailClosedTestNonPatientCompartmentService extends FailClosedTestServiceBase implements INonPatientCompartmentResourceService
{
}
