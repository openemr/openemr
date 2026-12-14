<?php

/**
 * An allergy reaction that cannot be represented in OpenEMR storage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\FHIR;

use OpenEMR\Validators\ProcessingResult;

final class FhirAllergyReactionValidationResult extends ProcessingResult
{
    public function __construct(public readonly string $field, public readonly string $message)
    {
        parent::__construct();
        $this->setValidationMessages([$field => $message]);
    }
}
