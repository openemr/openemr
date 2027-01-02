<?php

/**
 * Write the paragraph onto one LBF field.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use Composer\Pcre\Preg;

class StatementApplier
{
    /** @var array<string, true> */
    private const ABBREVIATIONS = [
        'approx' => true,
        'dr' => true,
        'eq' => true,
        'etc' => true,
        'fig' => true,
        'mr' => true,
        'mrs' => true,
        'ms' => true,
        'sig' => true,
        'st' => true,
        'vs' => true,
        'vol' => true,
    ];
    /**
     * Merge generated text onto $paragraphField in overwrite or append mode.
     *
     * @param array<string, string> $current
     * @param list<array<string, mixed>> $actions
     * @return array<string, string>
     */
    public function apply(
        array $current,
        array $actions,
        string $mode,
        string $paragraphField,
        ?string $paragraphOverride = null
    ): array {
        Identifiers::assertFieldId($paragraphField);
        $existing = $current[$paragraphField] ?? '';
        $out = $current;
        if ($mode === 'overwrite') {
            $out[$paragraphField] = $paragraphOverride ?? StatementParagraph::fromActions($actions);
        } elseif ($paragraphOverride === null) {
            $out[$paragraphField] = $this->appendFindings($existing, $actions);
        } elseif ($paragraphOverride !== '') {
            $out[$paragraphField] = $this->appendText($existing, $paragraphOverride);
        }
        return $out;
    }

    /**
     * Each finding is one unit. Join only the ones not already stored.
     *
     * @param list<array<string, mixed>> $actions
     */
    private function appendFindings(string $existing, array $actions): string
    {
        $have = $this->sentenceTokens($existing);
        $missing = [];
        foreach ($actions as $action) {
            $sentence = trim(Values::asString($action['sentence'] ?? ''));
            if ($sentence === '') {
                continue;
            }
            $sentence = StatementParagraph::withTerminalMark($sentence);
            $tokens = $this->sentenceTokens($sentence);
            if ($tokens === [] || $this->tokenSequenceStored($have, $tokens)) {
                continue;
            }
            $missing[] = $sentence;
            foreach ($tokens as $token) {
                $have[] = $token;
            }
        }
        if ($missing === []) {
            return $existing;
        }
        $joined = $this->joinSentences($missing);
        if (trim($existing) === '') {
            return $joined;
        }

        return rtrim($existing) . $this->sentenceSeparator($existing) . $joined;
    }

    /**
     * A line break inside one finding stays part of that finding.
     */
    /**
     * @param list<string> $have
     * @param list<string> $need
     */
    private function tokenSequenceStored(array $have, array $need): bool
    {
        $count = count($need);
        $limit = count($have) - $count;
        for ($i = 0; $i <= $limit; $i++) {
            if (array_slice($have, $i, $count) === $need) {
                return true;
            }
        }

        return false;
    }

    /**
     * Field list the writer should persist for this paragraph.
     *
     * @return list<array{field_id:string}>
     */
    public function writeActions(string $paragraphField): array
    {
        return [['field_id' => $paragraphField]];
    }

    /**
     * Append only generated sentences that are not already in the paragraph.
     */
    private function appendText(string $existing, string $add): string
    {
        $have = trim($existing) === '' ? [] : $this->sentenceTokens($existing);
        $missing = [];
        foreach ($this->sentenceParts($add) as $part) {
            $norm = $this->normalizeSentence($part);
            if ($norm === '' || in_array($norm, $have, true)) {
                continue;
            }
            $missing[] = $part;
            $have[] = $norm;
        }
        if ($missing === []) {
            return $existing;
        }
        $joined = $this->joinSentences($missing);
        if (trim($existing) === '') {
            return $joined;
        }

        return rtrim($existing) . $this->sentenceSeparator($existing) . $joined;
    }

    /**
     * @param list<string> $parts
     */
    private function joinSentences(array $parts): string
    {
        $text = '';
        foreach ($parts as $part) {
            if ($text === '') {
                $text = $part;
                continue;
            }
            $text = rtrim($text) . $this->sentenceSeparator($text) . $part;
        }

        return $text;
    }

    private function sentenceSeparator(string $existing): string
    {
        if ($this->endsWithAbbreviation($existing)) {
            return "\n";
        }
        if (StatementParagraph::endsWithTerminalMark($existing)) {
            return ' ';
        }

        return '. ';
    }

    /**
     * @return list<string>
     */
    private function sentenceParts(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if (Preg::match('/\R/u', $text) === 1) {
            $chunks = [];
            $current = '';
            foreach (Preg::split('/\R/u', $text) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    if ($current !== '') {
                        $chunks[] = $current;
                        $current = '';
                    }
                    continue;
                }
                if ($current === '') {
                    $current = $trimmed;
                    continue;
                }
                $startsNewSentence = $this->endsWithAbbreviation($current)
                    ? Preg::match('/^[\p{Ps}\'"\x{201C}\x{2018}]*\p{Lu}/u', $trimmed) === 1
                    : StatementParagraph::endsWithTerminalMark($current);
                if ($startsNewSentence) {
                    $chunks[] = $current;
                    $current = $trimmed;
                } else {
                    $current .= ' ' . $trimmed;
                }
            }
            if ($current !== '') {
                $chunks[] = $current;
            }
            $out = [];
            foreach ($chunks as $chunk) {
                foreach ($this->sentenceParts($chunk) as $part) {
                    $out[] = $part;
                }
            }

            return $out;
        }
        $out = [];
        $start = 0;
        $chars = mb_str_split($text, 1, 'UTF-8');
        $length = count($chars);
        for ($i = 0; $i < $length; $i++) {
            $ch = $chars[$i];
            if (!in_array($ch, ['.', '!', '?'], true)) {
                continue;
            }
            if ($ch === '.' && $this->periodIsAbbreviation($text, $i)) {
                continue;
            }
            $end = $i;
            $cursor = $i + 1;
            while ($cursor < $length) {
                $look = $chars[$cursor] ?? '';
                $isQuote = in_array($look, ['"', "'", "\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"], true);
                $isClose = $look !== '' && Preg::match('/\p{Pe}/u', $look) === 1;
                if (!$isQuote && !$isClose) {
                    break;
                }
                $end = $cursor;
                $cursor++;
            }
            $next = $cursor < $length ? $chars[$cursor] ?? '' : '';
            if ($next !== '' && Preg::match('/\s/u', $next) !== 1) {
                continue;
            }
            $part = trim(mb_substr($text, $start, $end - $start + 1, 'UTF-8'));
            if ($part !== '') {
                $out[] = $part;
            }
            $start = $cursor;
            while ($start < $length && Preg::match('/\s/u', $chars[$start] ?? '') === 1) {
                $start++;
            }
            $i = $start - 1;
        }
        $tail = trim(mb_substr($text, $start, null, 'UTF-8'));
        if ($tail !== '') {
            $out[] = $tail;
        }

        return $out;
    }

    /**
     * A period after an abbreviation stays inside the sentence. A unit
     * such as kg or cm ends the sentence. A single letter is an initial.
     */
    private function periodIsAbbreviation(string $text, int $periodIndex): bool
    {
        $before = mb_substr($text, 0, $periodIndex, 'UTF-8');
        if (Preg::match('/(\p{L}+)$/u', $before, $match) !== 1 || !isset($match[1])) {
            return false;
        }
        $word = mb_strtolower($match[1], 'UTF-8');
        if (mb_strlen($word, 'UTF-8') < 2) {
            return false;
        }

        return isset(self::ABBREVIATIONS[$word]);
    }

    /**
     * The last word is an abbreviation, so a following sentence needs its own line.
     */
    private function endsWithAbbreviation(string $text): bool
    {
        if (Preg::match('/(\p{L}+)\.\s*$/u', $text, $match) !== 1 || !isset($match[1])) {
            return false;
        }

        return isset(self::ABBREVIATIONS[mb_strtolower($match[1], 'UTF-8')]);
    }

    /**
     * Lowercase token used to compare sentence identity.
     */
    private function normalizeSentence(string $part): string
    {
        $norm = mb_strtolower(trim($part), 'UTF-8');
        $norm = Preg::replace('/\s+/u', ' ', $norm);

        return trim(rtrim($norm, '.'));
    }

    /**
     * @return list<string>
     */
    private function sentenceTokens(string $text): array
    {
        $out = [];
        foreach ($this->sentenceParts($text) as $part) {
            $norm = $this->normalizeSentence($part);
            if ($norm !== '') {
                $out[] = $norm;
            }
        }
        return $out;
    }
}
