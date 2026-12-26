<?php

/**
 * Resolve legacy Eye Form code strings to the code set that owns them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <rmagauran@gmail.com>
 * @copyright Copyright (c) 2026 Ray Magauran <rmagauran@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\Core\OEGlobalsBag;

final class CodeTypeResolver
{
    /**
     * Resolve a code saved with the CQM VALUESET code type to the code set that owns it.
     *
     * The code finder searches several diagnosis code sets at once. Some popup
     * versions label every result in a mixed search VALUESET, but billing must use
     * the owning code type (ICD10, SNOMED, etc.). Older issues saved that way are
     * normalized here when Eye Form reads them, instead of putting "VALUESET" rows
     * on the fee sheet.
     *
     * @param mixed $codetype Code type stored with the code.
     * @param mixed $code Billing code.
     * @param mixed $codedesc Description saved with the code, used to prefer an exact match.
     * @return string The owning code type, or the original type when it cannot be resolved.
     */
    public static function resolve(mixed $codetype, mixed $code, mixed $codedesc = ''): string
    {
        $codetype = trim(EyeFormData::text($codetype));
        $code = trim(EyeFormData::text($code));
        if ($codetype === '' || stripos($codetype, 'VALUESET') === false || $code === '') {
            return $codetype;
        }

        $codeTypes = OEGlobalsBag::getInstance()->get('code_types');
        if (!is_array($codeTypes)) {
            return $codetype;
        }

        $candidates = [];
        foreach ($codeTypes as $type => $meta) {
            $type = EyeFormData::text($type);
            if (!is_array($meta) || !((bool) ($meta['active'] ?? false)) || $type === 'VALUESET' || $type === 'OID') {
                continue;
            }

            $description = trim(\lookup_code_descriptions($type . ':' . $code));
            if ($description !== '') {
                $candidates[] = ['type' => $type, 'description' => $description];
            }
        }

        $wanted = trim(EyeFormData::text($codedesc));
        if ($wanted !== '') {
            $matches = [];
            foreach ($candidates as $candidate) {
                if (strcasecmp($candidate['description'], $wanted) === 0) {
                    $matches[] = $candidate['type'];
                }
            }

            // Only a unique description match resolves the code; an
            // ambiguous description leaves the stored type untouched.
            return count($matches) === 1 ? $matches[0] : $codetype;
        }

        // With no description to disambiguate, only a sole candidate owns
        // the code. Guessing the first configured system would silently
        // prefix a legacy diagnosis with the wrong procedure code type.
        return count($candidates) === 1 ? $candidates[0]['type'] : $codetype;
    }

    /**
     * Normalize a single "type:code" saved by an older Eye Form code search.
     */
    public static function normalize(mixed $value, mixed $codedesc = ''): string
    {
        $value = trim(EyeFormData::text($value));
        if ($value === '' || !str_contains($value, ':')) {
            return $value;
        }

        [$codetype, $code] = explode(':', $value, 2);
        $resolved = self::resolve($codetype, $code, $codedesc);
        return $resolved === $codetype ? $value : $resolved . ':' . $code;
    }
}
