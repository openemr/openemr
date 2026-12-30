<?php

/**
 * A clinician's specialty, as a C-CDA states it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cda;

use OpenEMR\Services\CodeTypesService;

/**
 * A provider taxonomy code when the clinician has one, else the SNOMED CT code
 * of the clinician's physician type.
 */
final readonly class ClinicianSpecialty
{
    private const SNOMED_CT_OID = '2.16.840.1.113883.6.96';

    private function __construct(
        public string $code,
        public string $title,
        public string $system,
        public string $systemName,
    ) {
    }

    /**
     * @param array<mixed> $details A user's details, with the role and physician type list entries
     */
    public static function fromUserDetails(array $details): self
    {
        $roleCode = self::text($details, 'provider_role_code');
        if ($roleCode === '') {
            return new self(
                self::text($details, 'physician_type_code'),
                self::text($details, 'physician_type'),
                self::SNOMED_CT_OID,
                'SNOMED CT',
            );
        }

        return new self(
            $roleCode,
            self::text($details, 'provider_role_title'),
            CodeTypesService::CODE_TYPE_OID_HEALTHCARE_PROVIDER_TAXONOMY,
            // This value set appears to be a subset of NUCC.
            'ValueSet Healthcare Provider Taxonomy (HIPAA)',
        );
    }

    /**
     * @param array<mixed> $details
     */
    private static function text(array $details, string $key): string
    {
        $value = $details[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
