<?php

/**
 * Isolated tests for CodeSearchQueryBuilder.
 *
 * These run without a database and assert the exact SQL fragment and bind values the
 * builder produces for the "description" search mode. They pin the two regressions that
 * previously shipped undetected in code_set_search():
 *
 *   1. the phrase guard was always true (str_starts_with($term, "")), and
 *   2. the wildcard was emitted inside the phrase quotes ("dia*"), where MySQL boolean
 *      mode treats "*" as inert - so "dia" never matched "diabetes".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\CodeTypes\Search;

use OpenEMR\Services\CodeTypes\Search\CodeSearchQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CodeSearchQueryBuilderIsolatedTest extends TestCase
{
    private const COLUMN = 'codes.code_text';

    /**
     * The headline regression (issue: "dia" returned nothing for diabetes).
     *
     * The old code emitted the phrase bind '"dia*"', where the trailing "*" is inert inside
     * quotes, so nothing matched. This pins the corrected behaviour across token lengths and
     * asserts the inert quoted-wildcard bind can never come back.
     */
    public function testDiabetesSearchNoLongerProducesInertQuotedWildcard(): void
    {
        $builder = new CodeSearchQueryBuilder();

        // A term at/above the FULLTEXT minimum uses a real boolean prefix match.
        $long = $builder->buildDescriptionWhere('diabetes', self::COLUMN, true);
        $this->assertSame(['+diabetes*'], $long->binds);
        $this->assertNotContains('"diabetes*"', $long->binds, 'The inert quoted-wildcard bug must not return.');

        // The reported case: "dia" is below the default min token length, so it matches
        // "diabetes" via a LIKE contains - never the old inert '"dia*"' phrase bind.
        $short = $builder->buildDescriptionWhere('dia', self::COLUMN, true);
        $this->assertSame(['%dia%'], $short->binds);
        $this->assertNotContains('"dia*"', $short->binds, 'The inert quoted-wildcard bug must not return.');

        // When the index min token length is 3, "dia" uses the FULLTEXT prefix directly.
        $shortIndexed = $builder->buildDescriptionWhere('dia', self::COLUMN, true, 3);
        $this->assertSame(['+dia*'], $shortIndexed->binds);
    }

    /**
     * @param list<string> $expectedBinds
     */
    #[DataProvider('descriptionCaseProvider')]
    public function testBuildDescriptionWhere(
        string $term,
        bool $hasFulltextIndex,
        int $minTokenLength,
        string $expectedSql,
        array $expectedBinds,
    ): void {
        $expr = (new CodeSearchQueryBuilder())
            ->buildDescriptionWhere($term, self::COLUMN, $hasFulltextIndex, $minTokenLength);

        $this->assertSame($expectedSql, $expr->sql);
        $this->assertSame($expectedBinds, $expr->binds);
    }

    /**
     * @return array<string, array{string, bool, int, string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function descriptionCaseProvider(): array
    {
        $match = '(1=1 AND MATCH(codes.code_text) AGAINST (? IN BOOLEAN MODE))';

        return [
            'term at/above min length uses boolean prefix match' => [
                'diabetes', true, 4, $match, ['+diabetes*'],
            ],
            'term below min length falls back to LIKE contains' => [
                'dia', true, 4, '(1=1 AND codes.code_text LIKE ?)', ['%dia%'],
            ],
            'two terms both get prefix wildcards' => [
                'heart attack', true, 4, $match, ['+heart* +attack*'],
            ],
            'explicit phrase is matched verbatim, no wildcard' => [
                '"heart attack"', true, 4, $match, ['"heart attack"'],
            ],
            'short token falls back to LIKE under fulltext' => [
                'hi', true, 4,
                '(1=1 AND codes.code_text LIKE ?)',
                ['%hi%'],
            ],
            'mixed long and short: prefix match AND like' => [
                'hi diabetes', true, 4,
                '(1=1 AND MATCH(codes.code_text) AGAINST (? IN BOOLEAN MODE) AND codes.code_text LIKE ?)',
                ['+diabetes*', '%hi%'],
            ],
            'min token length knob lets a 3-char term use the index' => [
                'abc', true, 3, $match, ['+abc*'],
            ],
            'no fulltext index: every token becomes a LIKE contains' => [
                'heart attack', false, 4,
                '(1=1 AND codes.code_text LIKE ? AND codes.code_text LIKE ?)',
                ['%heart%', '%attack%'],
            ],
            'phrase syntax without a fulltext index degrades to LIKE' => [
                '"heart"', false, 4,
                '(1=1 AND codes.code_text LIKE ?)',
                ['%heart%'],
            ],
            'LIKE wildcards in the term are escaped' => [
                '50%', false, 4,
                '(1=1 AND codes.code_text LIKE ?)',
                ['%50\\%%'],
            ],
            // A FULLTEXT word boundary inside one token (here the comma) is split out, so each
            // emitted "+word*" stays a single word and keeps its prefix wildcard. Previously
            // "diab,mell" became "+diab,mell*", which MySQL reads as an exact "diab".
            'embedded delimiter is split into separate prefix words' => [
                'diab,mell', true, 4, $match, ['+diab* +mell*'],
            ],
            // An explicit phrase is bound verbatim, so internal punctuation MySQL keeps - the
            // apostrophe in "Crohn's disease" - survives instead of being re-joined as a
            // non-matching "Crohn s disease".
            'explicit phrase preserves an internal apostrophe' => [
                "\"Crohn's disease\"", true, 4, $match, ["\"Crohn's disease\""],
            ],
            // The FULLTEXT parser treats "_" as a word character, so "diabetes_mellitus" is one
            // indexed token. The term must stay whole ("+diabetes_mell*") instead of splitting
            // into "+diabetes* +mell*", whose required "+mell*" would exclude the row.
            'underscore is kept inside a prefix word' => [
                'diabetes_mell', true, 4, $match, ['+diabetes_mell*'],
            ],
            // A quoted phrase whose words are all below the index minimum can never match via
            // FULLTEXT, so it degrades to a literal LIKE contains instead of returning nothing.
            'phrase with no indexable word falls back to LIKE' => [
                '"hi"', true, 4, '(1=1 AND codes.code_text LIKE ?)', ['%hi%'],
            ],
            // Apostrophe tokenisation differs between MySQL (word char) and MariaDB (boundary),
            // so a token containing one is matched with an engine-neutral literal LIKE rather
            // than a non-portable "+word*".
            'apostrophe token uses an engine-neutral LIKE' => [
                "O'Brien", true, 4, '(1=1 AND codes.code_text LIKE ?)', ["%O'Brien%"],
            ],
            'apostrophe token alongside a normal prefix word' => [
                "O'Brien heart", true, 4,
                '(1=1 AND MATCH(codes.code_text) AGAINST (? IN BOOLEAN MODE) AND codes.code_text LIKE ?)',
                ['+heart*', "%O'Brien%"],
            ],
            // A punctuation-only term has no FULLTEXT word; it must still add a (restrictive)
            // escaped LIKE instead of degrading to "(1=1)" and matching every row.
            'punctuation-only term stays restrictive via escaped LIKE' => [
                '%', true, 4, '(1=1 AND codes.code_text LIKE ?)', ['%\\%%'],
            ],
            'empty term is a harmless tautology' => [
                '   ', true, 4, '(1=1)', [],
            ],
        ];
    }
}
