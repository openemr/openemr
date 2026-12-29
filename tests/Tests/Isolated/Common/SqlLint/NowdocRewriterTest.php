<?php

/**
 * Tests that new SQL lands in the right nowdocs with the right indentation
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\SqlLint;

use OpenEMR\Common\SqlLint\NowdocFinder;
use OpenEMR\Common\SqlLint\NowdocRewriter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class NowdocRewriterTest extends TestCase
{
    private const EXPECTED = <<<'PHP'
        <?php
        $a = <<<'SQL'
            SELECT a

            FROM t
            SQL;
        $b = <<<SQL
            SELECT $b
            SQL;
        $c = <<<'MYSQL'
            SELECT c
            MYSQL;
        $d = <<<'SQL'
            SQL;
        $e = 'SELECT e';
        $f = <<<'SQL'
        SELECT
            f
        SQL;
        PHP;

    public function testRewritesEachBodyAtItsClosingMarkerIndentation(): void
    {
        $nowdocs = (new NowdocFinder())->find(NowdocFinderTest::SOURCE);

        $result = (new NowdocRewriter())->rewrite(NowdocFinderTest::SOURCE, $nowdocs, ["SELECT a\n\nFROM t", "SELECT\n    f"]);

        self::assertSame(self::EXPECTED, $result);
    }

    public function testRequiresOneSqlStringPerNowdoc(): void
    {
        $nowdocs = (new NowdocFinder())->find(NowdocFinderTest::SOURCE);

        $this->expectException(\InvalidArgumentException::class);
        (new NowdocRewriter())->rewrite(NowdocFinderTest::SOURCE, $nowdocs, ['SELECT a']);
    }

    public function testRefusesSqlThePhpWouldNotEvaluateTo(): void
    {
        // An empty body leaves an empty nowdoc, which the finder skips.
        $nowdocs = (new NowdocFinder())->find(NowdocFinderTest::SOURCE);

        $this->expectException(\LogicException::class);
        (new NowdocRewriter())->rewrite(NowdocFinderTest::SOURCE, $nowdocs, ['', 'SELECT f']);
    }
}
