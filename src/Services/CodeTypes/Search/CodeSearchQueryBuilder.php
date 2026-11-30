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
            return $this->phraseMatch($qualifiedColumn, $tokens);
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
     * the meaning of the generated boolean expression.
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
     * Opt-in phrase search: the user wrapped the whole input in double quotes.
     */
    private function isExplicitPhrase(string $trimmed): bool
    {
        return strlen($trimmed) >= 2
            && str_starts_with($trimmed, '"')
            && str_ends_with($trimmed, '"');
    }

    /**
     * @param list<string> $tokens
     */
    private function phraseMatch(string $qualifiedColumn, array $tokens): CodeSearchExpr
    {
        return new CodeSearchExpr(
            '(1=1 AND MATCH(' . $qualifiedColumn . ') AGAINST (? IN BOOLEAN MODE))',
            ['"' . implode(' ', $tokens) . '"'],
        );
    }

    /**
     * Required prefix match on each token long enough for the FULLTEXT index ("+tok*"),
     * with any sub-minimum tokens handled by an additional LIKE so they still constrain
     * the result instead of silently emptying it.
     *
     * @param list<string> $tokens
     */
    private function booleanPrefixMatch(string $qualifiedColumn, array $tokens, int $minTokenLength): CodeSearchExpr
    {
        $longTokens = [];
        $shortTokens = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token) >= $minTokenLength) {
                $longTokens[] = $token;
            } else {
                $shortTokens[] = $token;
            }
        }

        $sql = '(1=1';
        $binds = [];

        if ($longTokens !== []) {
            $sql .= ' AND MATCH(' . $qualifiedColumn . ') AGAINST (? IN BOOLEAN MODE)';
            $binds[] = implode(' ', array_map(static fn(string $token): string => '+' . $token . '*', $longTokens));
        }

        foreach ($shortTokens as $token) {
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
