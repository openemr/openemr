<?php

/**
 * Tests reading changed lines from git diff hunk headers
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\SqlLint;

use OpenEMR\Common\SqlLint\ChangedLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

#[Group('isolated')]
final class ChangedLinesTest extends TestCase
{
    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     * @return array<string, array{string, list<int>}>
     */
    public static function diffProvider(): array
    {
        return [
            'one line, count left out' => ["@@ -1 +1 @@\n-a\n+b\n", [1]],
            'lines added' => ["@@ -3,0 +4,2 @@ CREATE TABLE\n+a\n+b\n", [4, 5]],
            'lines deleted' => ["@@ -5,2 +4,0 @@\n-a\n-b\n", []],
            'several hunks' => ["diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+b\n@@ -9,2 +9,3 @@\n", [1, 9, 10, 11]],
            'no diff' => ['', []],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('diffProvider')]
    public function testReadsTheNewSideOfEachHunk(string $diff, array $expected): void
    {
        self::assertSame($expected, array_keys(ChangedLines::fromDiff($diff)));
    }

    public function testRejectsAHunkHeaderItCannotRead(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('@@ -1 +x @@');
        ChangedLines::fromDiff("@@ -1 +x @@\n");
    }

    public function testComparesTheWorkingTreeWithTheBase(): void
    {
        $filesystem = new Filesystem();
        $dir = Path::join(sys_get_temp_dir(), uniqid('changed-lines-', true));
        try {
            $filesystem->dumpFile(Path::join($dir, 'old.sql'), "a\nb\nc\n");
            $this->git($dir, 'init', '--quiet');
            $this->git($dir, 'add', 'old.sql');
            $this->git($dir, 'commit', '--quiet', '-m', 'base');
            $filesystem->dumpFile(Path::join($dir, 'old.sql'), "a\nB\nc\nd\n");
            $filesystem->dumpFile(Path::join($dir, 'new.sql'), "a\n");

            $changed = new ChangedLines($dir);
            $base = $changed->base('HEAD');
            self::assertSame([2, 4], array_keys($changed->since($base, 'old.sql') ?? []));
            self::assertNull($changed->since($base, 'new.sql'));
        } finally {
            $filesystem->remove($dir);
        }
    }

    public function testIgnoresInterHunkContextAndFollowsRenames(): void
    {
        $filesystem = new Filesystem();
        $dir = Path::join(sys_get_temp_dir(), uniqid('changed-lines-', true));
        try {
            $filesystem->dumpFile(Path::join($dir, 'gap.sql'), "a\nb\nc\nd\n");
            $filesystem->dumpFile(Path::join($dir, 'old.sql'), "line 1\nline 2\nline 3\nline 4\nline 5\n");
            $this->git($dir, 'init', '--quiet');
            $this->git($dir, 'config', 'diff.interHunkContext', '3');
            $this->git($dir, 'add', '.');
            $this->git($dir, 'commit', '--quiet', '-m', 'base');
            $filesystem->dumpFile(Path::join($dir, 'gap.sql'), "A\nb\nc\nD\n");
            $this->git($dir, 'mv', 'old.sql', 'moved.sql');
            $filesystem->dumpFile(Path::join($dir, 'moved.sql'), "line 1\nline 2\nline three\nline 4\nline 5\n");

            $changed = new ChangedLines($dir);
            $base = $changed->base('HEAD');
            self::assertSame([1, 4], array_keys($changed->since($base, 'gap.sql') ?? []));
            self::assertSame([3], array_keys($changed->since($base, 'moved.sql') ?? []));
        } finally {
            $filesystem->remove($dir);
        }
    }

    private function git(string $dir, string ...$arguments): void
    {
        $command = ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', ...$arguments];
        (new Process($command, $dir))->mustRun();
    }
}
