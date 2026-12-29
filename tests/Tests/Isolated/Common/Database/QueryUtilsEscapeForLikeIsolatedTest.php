<?php

/**
 * Isolated tests for QueryUtils::escapeForLike().
 *
 * escapeForLike is a pure string helper (no database), so it is exercised here without a
 * connection. It must escape the LIKE wildcard characters (% and _) and the backslash
 * escape character, and leave everything else - including the surrounding "%"/"_" the
 * caller adds - untouched.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryUtilsEscapeForLikeIsolatedTest extends TestCase
{
    #[DataProvider('escapeForLikeProvider')]
    public function testEscapeForLike(string $input, string $expected): void
    {
        $this->assertSame($expected, QueryUtils::escapeForLike($input));
    }

    /**
     * Each case lists the raw input and the expected escaped output. Byte sequences are
     * spelled out in the keys because backslashes in PHP literals are easy to miscount.
     *
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function escapeForLikeProvider(): array
    {
        return [
            // no metacharacters: returned verbatim, and crucially no surrounding % is added
            'plain word unchanged' => ['diabetes', 'diabetes'],
            'spaces and digits unchanged' => ['Type 2 diabetes', 'Type 2 diabetes'],
            'empty string' => ['', ''],

            // percent -> backslash-percent
            'trailing percent' => ['50%', '50\\%'],
            'surrounding percents' => ['%hi%', '\\%hi\\%'],

            // underscore -> backslash-underscore
            'underscore' => ['a_b', 'a\\_b'],

            // a single backslash -> two backslashes
            'backslash' => ['a\\b', 'a\\\\b'],

            // every escaped character at once: % _ \  ->  \% \_ \\
            'all metacharacters together' => ['%_\\', '\\%\\_\\\\'],
        ];
    }

    /**
     * Documents the intended call shape: the helper escapes only the literal part, and the
     * caller wraps it in the "%" that define a "contains" match - matching what
     * CodeSearchQueryBuilder emits.
     */
    public function testWrappedForContainsMatchEscapesOnlyTheLiteral(): void
    {
        $this->assertSame('%50\\%%', '%' . QueryUtils::escapeForLike('50%') . '%');
    }
}
