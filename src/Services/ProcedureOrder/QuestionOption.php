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
     * Parses one ";"-separated choice. Text after a second ":" is ignored. The
     * code is trimmed because saveProcedureAnswers() stores answers trimmed.
     */
    public static function fromChoice(string $choice): self
    {
        $parts = explode(':', $choice);
        $label = $parts[0];
        $code = trim($parts[1] ?? '');
        return new self($label, $code === '' ? trim($label) : $code);
    }

    /**
     * Saved answers as option codes. Orders saved while the form posted the
     * label for a code of "0" hold that label, so it becomes "0" unless it is
     * itself the code of a choice.
     *
     * @param list<string> $choices
     * @param array<mixed> $answers
     * @return array<mixed>
     */
    public static function answerCodes(array $choices, array $answers): array
    {
        $options = array_map(self::fromChoice(...), $choices);
        $codes = array_column($options, 'code');
        $zeroLabels = array_map(
            static fn(self $option): string => trim($option->label),
            array_filter($options, static fn(self $option): bool => $option->code === '0')
        );
        return array_map(
            static fn(mixed $answer): mixed => !in_array($answer, $codes, true) && in_array($answer, $zeroLabels, true)
                ? '0'
                : $answer,
            $answers
        );
    }
}
