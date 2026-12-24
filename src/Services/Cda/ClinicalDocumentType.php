<?php

/**
 * What kind of clinical XML an uploaded document is, and so whether the C-CDA import can read it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use Composer\Pcre\Preg;

/**
 * Each value is the name of the document category that holds the type.
 */
enum ClinicalDocumentType: string
{
    /** C-CDA (its CCD template included) and QRDA Category I */
    case Ccda = 'CCDA';

    /** A CCD from before C-CDA (HITSP C32), whose sections the C-CDA import doesn't know */
    case LegacyCcd = 'CCD';

    /** ASTM Continuity of Care Record */
    case Ccr = 'CCR';

    /** The document templates C-CDA defines, the US Realm Header among them, are all under this OID */
    private const CCDA_DOCUMENT_TEMPLATE = '/\broot\s*=\s*["\']2\.16\.840\.1\.113883\.10\.20\.22\.1\.\d+["\']/';

    private const C32_TEMPLATE = '/\broot\s*=\s*["\']2\.16\.840\.1\.113883\.3\.88\.11\.32\.1["\']/';

    /**
     * The type of this document, or null when it isn't a clinical document.
     *
     * A document can claim both C32 and C-CDA. The C-CDA import reads it, so it counts as C-CDA.
     */
    public static function tryFromContent(string $content): ?self
    {
        if (Preg::isMatch('/<ClinicalDocument\b/', $content)) {
            $isLegacy = Preg::isMatch(self::C32_TEMPLATE, $content)
                && !Preg::isMatch(self::CCDA_DOCUMENT_TEMPLATE, $content);
            return $isLegacy ? self::LegacyCcd : self::Ccda;
        }

        return Preg::isMatch('/<(?:ccr:)?ContinuityOfCareRecord\b/', $content) ? self::Ccr : null;
    }

    /** Whether the C-CDA import reads documents of this type. */
    public function isImportable(): bool
    {
        return match ($this) {
            self::Ccda => true,
            self::LegacyCcd, self::Ccr => false,
        };
    }
}
