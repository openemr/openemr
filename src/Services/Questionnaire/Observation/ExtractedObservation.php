<?php

/**
 * An observation recorded from one answer to a questionnaire item, or a panel recorded from a
 * group, before it is stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

final readonly class ExtractedObservation
{
    /**
     * @param int $answerIndex which answer to the item this is, from 0, in response order
     * @param ExtractedValueType $valueType Panel for a group, which has members and no value
     * @param string $value a number for Quantity, a code for Coding, text for Text
     * @param ?string $unit the UCUM unit of a Quantity
     * @param string $valueSystem the system of a Coding
     * @param string $valueDisplay the display of a Coding
     * @param list<ExtractedObservation> $members a panel's members
     */
    public function __construct(
        public ExtractionRule $rule,
        public int $answerIndex,
        public ExtractedValueType $valueType,
        public string $value = '',
        public ?string $unit = null,
        public string $valueSystem = '',
        public string $valueDisplay = '',
        public array $members = [],
    ) {
    }

    /**
     * The same observation with other members.
     *
     * @param list<ExtractedObservation> $members
     */
    public function withMembers(array $members): self
    {
        return new self(
            $this->rule,
            $this->answerIndex,
            $this->valueType,
            $this->value,
            $this->unit,
            $this->valueSystem,
            $this->valueDisplay,
            $members,
        );
    }
}
