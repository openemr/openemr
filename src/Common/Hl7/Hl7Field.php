<?php

/**
 * One field of an HL7 v2 segment, read by component.
 *
 * Lab identifiers such as OBR-2, OBR-3, PID-18, and PV1-19 put the identifier in
 * component 1; the later components name the assigning authority.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Hl7;

final class Hl7Field
{
    /**
     * The first component of a field, trimmed. An empty field and the HL7
     * explicit null ('""') both yield ''.
     *
     * @param non-empty-string $componentSeparator
     */
    public static function firstComponent(string $field, string $componentSeparator): string
    {
        $component = trim(explode($componentSeparator, $field)[0]);

        return $component === '""' ? '' : $component;
    }
}
