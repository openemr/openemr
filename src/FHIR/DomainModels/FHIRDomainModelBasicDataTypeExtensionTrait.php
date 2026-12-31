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

use OpenEMR\FHIR\R4\FHIRElement;

trait FHIRDomainModelBasicDataTypeExtensionTrait
{
    public function jsonSerialize(): mixed
    {
        $json = parent::jsonSerialize();
        // A FHIR primitive such as FHIRDateTime serializes to its scalar value, which has no keys to rewrite
        if (!is_array($json)) {
            return $json;
        }
        if ($this instanceof FHIRElement) {
            if (empty($json['value']) && !empty($this->getExtension())) {
                unset($json['value']);
                $json['_extension'] = [];
                foreach ($this->getExtension() as $extension) {
                    $json['_extension'][] = $extension->jsonSerialize();
                }
            }
        }

        return $json;
    }
}
