<?php

/**
 * Tests how sqruff is run over a batch of SQL and how its report is read
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\SqlLint;

use OpenEMR\Common\SqlLint\Sqruff;
use OpenEMR\Common\SqlLint\Violation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

#[Group('isolated')]
final class SqruffTest extends TestCase
{
    private Filesystem $filesystem;
    private string $dir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->dir = Path::join(sys_get_temp_dir(), uniqid('sqruff-test-', true));
        $this->filesystem->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->dir);
    }

    public function testLintReportsTheViolationsOfEachStringInOrder(): void
    {
        $sqruff = new Sqruff(FakeSqruff::write($this->dir), Path::join($this->dir, '.sqruff'));

        $violations = $sqruff->lint(["SELECT 1\nFROM bad", 'SELECT 2', 'broken']);

        self::assertEquals([
            [new Violation(2, 3, 'LT01', 'Bad SQL')],
            [],
            [new Violation(1, 1, null, 'Unparsable section')],
        ], $violations);
        self::assertTrue($violations[2][0]->isParseError());
        self::assertFalse($violations[0][0]->isParseError());
    }

    public function testFixReturnsEachStringAsSqruffLeftIt(): void
    {
        $sqruff = new Sqruff(FakeSqruff::write($this->dir), Path::join($this->dir, '.sqruff'));

        self::assertSame(["SELECT a\nFROM good", 'SELECT 2'], $sqruff->fix(["select a\nFROM bad", 'SELECT 2']));
    }

    public function testAnEmptyBatchRunsNothing(): void
    {
        $sqruff = new Sqruff(Path::join($this->dir, 'missing'), Path::join($this->dir, '.sqruff'));

        self::assertSame([], $sqruff->lint([]));
        self::assertSame([], $sqruff->fix([]));
    }

    public function testFailsWhenSqruffDoesNotReportJson(): void
    {
        $sqruff = new Sqruff(FakeSqruff::write($this->dir, FakeSqruff::NOT_JSON), Path::join($this->dir, '.sqruff'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sqruff did not report JSON: Error: no such config');
        $sqruff->lint(['SELECT 1']);
    }
}
