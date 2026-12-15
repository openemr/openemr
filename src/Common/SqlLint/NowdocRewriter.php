<?php

/**
 * Writes new SQL into the nowdocs of a PHP file
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

final readonly class NowdocRewriter
{
    public function __construct(
        private NowdocFinder $finder = new NowdocFinder(),
    ) {
    }

    /**
     * Replaces each nowdoc's body with its new SQL, indented to the closing
     * marker, and checks that PHP would evaluate every nowdoc to its new SQL.
     *
     * @param list<SqlNowdoc> $nowdocs the nowdocs NowdocFinder found in $source
     * @param list<string> $sqls the new SQL for each nowdoc, in the same order
     */
    public function rewrite(string $source, array $nowdocs, array $sqls): string
    {
        if (count($nowdocs) !== count($sqls)) {
            throw new \InvalidArgumentException('Give one SQL string for each nowdoc.');
        }
        $result = $source;
        // Replace from the end so each replacement leaves earlier offsets unchanged.
        foreach (array_reverse(array_keys($nowdocs)) as $index) {
            $nowdoc = $nowdocs[$index];
            $result = substr_replace($result, $this->indent($sqls[$index], $nowdoc->indentation), $nowdoc->bodyStart, $nowdoc->bodyLength);
        }

        $written = array_map(static fn(SqlNowdoc $nowdoc): string => $nowdoc->sql, $this->finder->find($result));
        if ($written !== $sqls) {
            throw new \LogicException('The rewritten nowdocs do not evaluate to the new SQL.');
        }
        return $result;
    }

    private function indent(string $sql, string $indentation): string
    {
        return implode("\n", array_map(
            static fn(string $line): string => $line === '' ? '' : $indentation . $line,
            explode("\n", $sql),
        ));
    }
}
