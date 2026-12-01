<?php

/**
 * Builds the "description" mode WHERE clause for a code-set search.
 *
 * This is the pure, database-free core of the description search that used to live
 * inline in custom/code_types.inc.php (code_set_search()). It turns a raw user search
 * term into one of:
 *
 *   - a FULLTEXT boolean-mode prefix match ("+dia*"), so "dia" matches "diabetes";
 *   - an explicit phrase match, when the user wrapped the whole term in double quotes;
 *   - a LIKE "contains" fallback, when the target column has no FULLTEXT index.
 *
 * It takes no dependencies and touches no database (the caller decides whether a
 * FULLTEXT index exists and passes that in as a boolean), so every branch is covered
 * by a fast isolated unit test. The two historical bugs this class replaces were both
 * pure string-construction mistakes - an always-true phrase guard and a wildcard placed
 * inside the phrase quotes ("dia*") where MySQL treats it as inert - exactly the kind of
 * defect an isolated test catches and an untestable inline string does not.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\CodeTypes\Search;

use OpenEMR\Common\Database\QueryUtils;

final class CodeSearchQueryBuilder
{
    /**
     * Assumed FULLTEXT minimum token length when the caller does not specify one.
     *
     * The real minimum is fixed at server start (ft_min_token_len = 4 for MyISAM/Aria,
     * innodb_ft_min_token_len = 3 for InnoDB) and cannot be read cheaply on this hot path,
     * so we default to the larger value (4). Overestimating is the safe error: a short
     * token is routed to LIKE (correct, slightly slower) rather than packed into a required
     * "+tok*" term that the index cannot satisfy and that would empty the result set.
     */
    public const int DEFAULT_MIN_FULLTEXT_TOKEN_LENGTH = 4;

    /**
     * @param string $searchTerm      The raw term as typed by the user.
     * @param string $qualifiedColumn The fully-qualified, already-trusted description column
     *                               (e.g. "codes.code_text"). This is a schema identifier
     *                               chosen by the caller, never user input, and is emitted
     *                               verbatim; values always travel as bound parameters.
     * @param bool   $hasFulltextIndex Whether $qualifiedColumn is backed by a FULLTEXT index.
     * @param int    $minFulltextTokenLength Minimum token length that may use the FULLTEXT index;
     *                               shorter tokens fall back to LIKE.
     */
    public function buildDescriptionWhere(
        string $searchTerm,
        string $qualifiedColumn,
        bool $hasFulltextIndex,
        int $minFulltextTokenLength = self::DEFAULT_MIN_FULLTEXT_TOKEN_LENGTH,
    ): CodeSearchExpr {
        $trimmed = trim($searchTerm);
        $tokens = $this->tokenize($trimmed);

        if ($tokens === []) {
            // Nothing searchable: a tautology that neither matches nor restricts, so the
            // caller's surrounding clause behaves as if no description filter was given.
            return new CodeSearchExpr('(1=1)', []);
        }

        if (!$hasFulltextIndex) {
            return $this->likeContainsAll($qualifiedColumn, $tokens);
        }

        if ($this->isExplicitPhrase($trimmed)) {
            return $this->phraseMatch($qualifiedColumn, $trimmed);
        }

        return $this->booleanPrefixMatch(
            $qualifiedColumn,
            $tokens,
            $this->normalizeMinTokenLength($minFulltextTokenLength),
        );
    }

    /**
     * Split on whitespace and the MySQL boolean-mode operator characters in one pass, which
     * both tokenises the phrase and strips operator characters that would otherwise change
     * the meaning of the generated boolean expression. Ordinary punctuation that is not a
     * boolean operator (commas, periods, %, _ ...) is deliberately kept here so the LIKE
     * fallback can match it literally; the FULLTEXT path splits it off separately via
     * fulltextWords() where a stray delimiter would corrupt a "+tok*" term.
     *
     * @return list<string>
     */
    private function tokenize(string $trimmed): array
    {
        if ($trimmed === '') {
            return [];
        }

        $tokens = preg_split('/[\s+\-*"\'()~<>@]+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY);

        return $tokens === false ? [] : $tokens;
    }

    /**
     * Break a single whitespace/operator token into the words the built-in FULLTEXT parser
     * recognises, by splitting on every run of characters the parser treats as a word
     * boundary. Those are the non-alphanumeric characters except the underscore: the parser
     * counts "_" as a word character, so "diabetes_mellitus" is one indexed token. Splitting
     * on the underscore would emit "+diabetes* +mell*", whose required "+mell*" has no matching
     * word and excludes the row; keeping it emits "+diabetes_mell*", which matches. (The
     * apostrophe, by contrast, is a boundary - "Crohn's" indexes as "crohn" + "s" - so it is
     * left to split normally.) Ordinary punctuation the operator-only tokenize() keeps, such as
     * the comma in "diab,mell", is still split here so it cannot corrupt a "+word*" term.
     *
     * Verified against the dev stack's engine (MariaDB 12.3, InnoDB FULLTEXT).
     *
     * @return list<string>
     */
    private function fulltextWords(string $token): array
    {
        $words = preg_split('/[^\p{L}\p{N}_]+/u', $token, -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }

    /**
     * Opt-in phrase search: the user wrapped the whole input in double quotes.
     */
    private function isExplicitPhrase(string $trimmed): bool
    {
        return strlen($trimmed) >= 2
            && str_starts_with($trimmed, '"')
            && str_ends_with($trimmed, '"');
    }

    /**
     * Explicit phrase search. The surrounding double quotes are stripped and the inner text is
     * bound verbatim, so MySQL's own parser decides the word boundaries inside the phrase. Re-
     * joining the tokenised words instead would discard internal punctuation the parser keeps -
     * notably the apostrophe in "Crohn's disease", which tokenize() splits into "Crohn" and "s",
     * turning the phrase into a non-matching "Crohn s disease". Any embedded double quote is
     * removed because it would otherwise terminate the bound phrase early.
     *
     * @param string $trimmedPhrase The trimmed term, including its surrounding double quotes.
     */
    private function phraseMatch(string $qualifiedColumn, string $trimmedPhrase): CodeSearchExpr
    {
        $inner = str_replace('"', '', substr($trimmedPhrase, 1, -1));

        return new CodeSearchExpr(
            '(1=1 AND MATCH(' . $qualifiedColumn . ') AGAINST (? IN BOOLEAN MODE))',
            ['"' . $inner . '"'],
        );
    }

    /**
     * Required prefix match on each FULLTEXT word long enough for the index ("+word*"), with
     * any sub-minimum words handled by an additional LIKE so they still constrain the result
     * instead of silently emptying it. Tokens are first broken into FULLTEXT words (see
     * fulltextWords()) so that embedded punctuation cannot corrupt a "+word*" term.
     *
     * @param list<string> $tokens
     */
    private function booleanPrefixMatch(string $qualifiedColumn, array $tokens, int $minTokenLength): CodeSearchExpr
    {
        $longWords = [];
        $shortWords = [];
        foreach ($tokens as $token) {
            foreach ($this->fulltextWords($token) as $word) {
                if (mb_strlen($word) >= $minTokenLength) {
                    $longWords[] = $word;
                } else {
                    $shortWords[] = $word;
                }
            }
        }

        $sql = '(1=1';
        $binds = [];

        if ($longWords !== []) {
            $sql .= ' AND MATCH(' . $qualifiedColumn . ') AGAINST (? IN BOOLEAN MODE)';
            $binds[] = implode(' ', array_map(static fn(string $word): string => '+' . $word . '*', $longWords));
        }

        foreach ($shortWords as $token) {
            $sql .= ' AND ' . $qualifiedColumn . ' LIKE ?';
            $binds[] = $this->likeContains($token);
        }

        return new CodeSearchExpr($sql . ')', $binds);
    }

    /**
     * @param list<string> $tokens
     */
    private function likeContainsAll(string $qualifiedColumn, array $tokens): CodeSearchExpr
    {
        $sql = '(1=1';
        $binds = [];
        foreach ($tokens as $token) {
            $sql .= ' AND ' . $qualifiedColumn . ' LIKE ?';
            $binds[] = $this->likeContains($token);
        }

        return new CodeSearchExpr($sql . ')', $binds);
    }

    private function likeContains(string $token): string
    {
        // Wrap the token in "%...%" for a substring match. The token is escaped via
        // QueryUtils::escapeForLike so any LIKE metacharacters (%, _) the user typed match
        // literally rather than acting as wildcards - parameter binding alone does not do
        // this. See QueryUtils::escapeForLike for the full rationale.
        return '%' . QueryUtils::escapeForLike($token) . '%';
    }

    private function normalizeMinTokenLength(int $minTokenLength): int
    {
        return $minTokenLength >= 1 ? $minTokenLength : self::DEFAULT_MIN_FULLTEXT_TOKEN_LENGTH;
    }
}
