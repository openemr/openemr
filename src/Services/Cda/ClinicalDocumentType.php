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

use OpenEMR\Common\Utils\XmlUtils;
use XMLReader;

/**
 * Each value is the name of the document category that holds the type.
 */
enum ClinicalDocumentType: string
{
    /** C-CDA (its CCD template included) and QRDA Category I */
    case Ccda = 'CCDA';

    /** A CCD from before C-CDA (HL7 CCD 1.0 or HITSP C32), whose sections the C-CDA import doesn't know */
    case LegacyCcd = 'CCD';

    /** ASTM Continuity of Care Record */
    case Ccr = 'CCR';

    /** The document templates C-CDA defines, the US Realm Header among them, are all under this OID */
    private const CCDA_DOCUMENT_TEMPLATES = '2.16.840.1.113883.10.20.22.1.';

    /** HITSP C32, and the HL7 CCD 1.0 it builds on */
    private const OLDER_CCD_TEMPLATES = ['2.16.840.1.113883.3.88.11.32.1', '2.16.840.1.113883.10.20.1'];

    /**
     * The type of this document, or null when it isn't a clinical document.
     *
     * A document can claim both an older CCD and C-CDA. The C-CDA import reads it, so it counts as C-CDA.
     *
     * This reads only the start of the document, so it says nothing about the rest. See isValidXml().
     */
    public static function tryFromContent(string $content): ?self
    {
        if ($content === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $reader = XMLReader::XML($content, null, LIBXML_NONET | LIBXML_PARSEHUGE);
            return $reader instanceof XMLReader ? self::fromReader($reader) : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Whether the whole document parses. A type can be recognized in one that is cut off or broken further down. */
    public static function isValidXml(string $content): bool
    {
        return XmlUtils::tryLoadString($content, LIBXML_PARSEHUGE) !== null;
    }

    private static function fromReader(XMLReader $reader): ?self
    {
        do {
            if (!$reader->read()) {
                return null;
            }
        } while ($reader->nodeType !== XMLReader::ELEMENT);

        return match ($reader->localName) {
            'ClinicalDocument' => self::fromTemplates(self::documentTemplates($reader)),
            'ContinuityOfCareRecord' => self::Ccr,
            default => null,
        };
    }

    /**
     * @param list<string> $templates
     */
    private static function fromTemplates(array $templates): self
    {
        foreach ($templates as $template) {
            if (str_starts_with($template, self::CCDA_DOCUMENT_TEMPLATES)) {
                return self::Ccda;
            }
        }
        return array_intersect(self::OLDER_CCD_TEMPLATES, $templates) === [] ? self::Ccda : self::LegacyCcd;
    }

    /**
     * The template IDs the document itself declares. Those of its sections, entries and any document inside it say
     * nothing about the document, so only the root element's own children count.
     *
     * @return list<string>
     */
    private static function documentTemplates(XMLReader $reader): array
    {
        $templates = [];
        $more = $reader->read();
        while ($more && $reader->depth > 0) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'templateId') {
                $templates[] = trim((string) $reader->getAttribute('root'));
            }
            $more = $reader->next();
        }
        return $templates;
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
