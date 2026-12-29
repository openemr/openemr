<?php

/**
 * Service with no compartment marker, for the fail-closed tests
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

/**
 * @internal Test fixture — extends FhirServiceBase without either marker.
 *
 * @codeCoverageIgnore Test fixture — not production code.
 */
final class FailClosedTestNonCompartmentService extends FailClosedTestServiceBase
{
}
