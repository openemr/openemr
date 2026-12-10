<?php

/**
 * Immutable result of building a code-search WHERE clause: a SQL fragment and its
 * ordered bind parameters.
 *
 * Kept as a value object so the query-building logic that produces it can be exercised
 * in isolation (no database) and asserted against exactly - both the emitted SQL and
 * the bind values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\CodeTypes\Search;

final readonly class CodeSearchExpr
{
    /**
     * @param string       $sql   A self-contained, parenthesised boolean WHERE fragment, e.g.
     *                            "(1=1 AND MATCH(codes.code_text) AGAINST (? IN BOOLEAN MODE))".
     * @param list<string> $binds The bind values, in the order the "?" placeholders appear in $sql.
     */
    public function __construct(
        public string $sql,
        public array $binds,
    ) {
    }
}
