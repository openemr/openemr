<?php

/*
 * FHIRDomainModelSerializationCleanupTrait.php
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\FHIR\DomainModels;

trait FHIRDomainModelBasicDataTypeExtensionTrait
{
    public function jsonSerialize(): mixed
    {
        // A FHIR primitive such as FHIRDateTime serializes to its scalar value, which has no keys to rewrite
        return parent::jsonSerialize();
    }
}
