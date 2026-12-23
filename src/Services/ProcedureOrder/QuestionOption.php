<?php

/**
 * One choice of an order-entry question, parsed from procedure_questions.options.
 *
 * The options column lists choices as "label:code" separated by ";". A choice
 * with no code, or an empty one, uses its label as the code. Codes such as "0"
 * are real codes that labs expect back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class QuestionOption
{
    private function __construct(
        public string $label,
        public string $code,
    ) {
    }

    /**
     * Parses one ";"-separated choice. Text after a second ":" is ignored.
     */
    public static function fromChoice(string $choice): self
    {
        $parts = explode(':', $choice);
        $label = $parts[0];
        $code = $parts[1] ?? '';
        return new self($label, $code === '' ? $label : $code);
    }
}
