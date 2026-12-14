<?php

/**
 * Tests which nowdocs count as SQL, and where their bodies sit in the source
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
use OpenEMR\Common\SqlLint\SqlNowdoc;
use PhpParser\Error;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class NowdocFinderTest extends TestCase
{
    public const SOURCE = <<<'PHP'
        <?php
        $a = <<<'SQL'
            select a
              from t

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
        select f
        SQL;
        PHP;

    public function testFindsOnlyNonEmptyNowdocsLabeledSql(): void
    {
        $nowdocs = (new NowdocFinder())->find(self::SOURCE);

        self::assertCount(2, $nowdocs);
        [$a, $f] = $nowdocs;

        self::assertSame("select a\n  from t\n", $a->sql);
        self::assertSame(3, $a->firstLine);
        self::assertSame('    ', $a->indentation);
        self::assertSame("    select a\n      from t\n", substr(self::SOURCE, $a->bodyStart, $a->bodyLength));

        self::assertSame('select f', $f->sql);
        self::assertSame(17, $f->firstLine);
        self::assertSame('', $f->indentation);
        self::assertSame('select f', substr(self::SOURCE, $f->bodyStart, $f->bodyLength));
    }

    public function testReturnsNowdocsInSourceOrder(): void
    {
        // The syntax tree puts an anonymous class's body before its arguments.
        $source = <<<'PHP'
            <?php
            $x = new class (<<<'SQL'
                select 1
                SQL) {
                public function q(): string
                {
                    return <<<'SQL'
                        select 2
                        SQL;
                }
            };
            PHP;

        $nowdocs = (new NowdocFinder())->find($source);

        self::assertSame(['select 1', 'select 2'], array_map(static fn(SqlNowdoc $nowdoc): string => $nowdoc->sql, $nowdocs));
    }

    public function testSkipsNowdocsHoldingOnlyBlankLines(): void
    {
        self::assertSame([], (new NowdocFinder())->find("<?php\n\$q = <<<'SQL'\n\n  \n    SQL;\n"));
    }

    public function testFindsNothingWithoutSqlNowdocs(): void
    {
        self::assertSame([], (new NowdocFinder())->find("<?php\necho 'SELECT 1';\n"));
    }

    public function testRejectsInvalidPhp(): void
    {
        $this->expectException(Error::class);
        (new NowdocFinder())->find("<?php\n\$a = ;\n");
    }
}
