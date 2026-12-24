<?php

/**
 * How one questionnaire item's answers are recorded as observations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

final readonly class ExtractionRule
{
    /**
     * @param string $codeSystem the system of the item's first code, as the Questionnaire gives it
     * @param string $category the FHIR observation category code, such as survey or vital-signs
     * @param ?string $unit the UCUM unit the item's numbers are in, if the Questionnaire names one
     * @param bool $isScore the item is calculated (SDC calculatedExpression), so a number is a score
     * @param bool $flaggedOnItem the item itself is flagged, not only an ancestor or the Questionnaire
     * @param bool $isGroup the item is a group recorded as a panel, its recorded descendants its members
     * @param ?string $usCoreCategory the US Core category (such as sdoh) a survey carries as well
     */
    public function __construct(
        public string $linkId,
        public string $codeSystem,
        public string $code,
        public string $display,
        public string $category,
        public ?string $unit,
        public bool $isScore,
        public bool $flaggedOnItem,
        public bool $isGroup,
        public ?string $usCoreCategory = null,
    ) {
    }
}
