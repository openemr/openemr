<?php

/**
 * Finds the lines of a file that a change touches, as git diff reports them
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

use Symfony\Component\Process\Process;

final readonly class ChangedLines
{
    public function __construct(
        private string $projectDir,
    ) {
    }

    /**
     * The commit a change starts from: the merge base of `$ref` and HEAD, as a
     * pull request diff measures it.
     */
    public function base(string $ref): string
    {
        return trim($this->git(['merge-base', '--end-of-options', $ref, 'HEAD'])->getOutput());
    }

    /**
     * The lines of `$path` in the working tree that differ from `$base`.
     *
     * A file renamed since `$base` is compared with its old path.
     *
     * @return ?array<int, true> line numbers, or null when the file is new since `$base`
     */
    public function since(string $base, string $path): ?array
    {
        $source = $this->git(['cat-file', '-e', $base . ':' . $path], mustRun: false)->isSuccessful()
            ? $path
            : $this->renamedFrom($base, $path);
        if ($source === null) {
            return null;
        }
        // Inter-hunk context 0 overrides diff.interHunkContext, which would merge
        // nearby hunks and count the unchanged lines between them.
        $diff = $this->git([
            'diff', '-U0', '--inter-hunk-context=0', '--find-renames', '--no-color', '--no-ext-diff',
            '--end-of-options', $base, '--', ...array_unique([$source, $path]),
        ]);
        return self::fromDiff($diff->getOutput());
    }

    /**
     * The path `$path` had at `$base`, when git sees it as renamed since then.
     */
    private function renamedFrom(string $base, string $path): ?string
    {
        $output = $this->git(['diff', '--name-status', '-z', '--find-renames', '--diff-filter=R', '--end-of-options', $base])->getOutput();
        // Each rename is three NUL-terminated fields: status, old path, new path.
        $fields = explode(chr(0), $output);
        for ($i = 0; $i + 2 < count($fields); $i += 3) {
            if ($fields[$i + 2] === $path) {
                return $fields[$i + 1];
            }
        }
        return null;
    }

    /**
     * Read the new-file line ranges from the hunk headers of a zero-context diff.
     *
     * @return array<int, true>
     */
    public static function fromDiff(string $diff): array
    {
        $lines = [];
        foreach (explode("\n", $diff) as $row) {
            if (!str_starts_with($row, '@@ ')) {
                continue;
            }
            // @@ -old[,count] +new[,count] @@ context
            $range = explode(' ', $row)[2] ?? '';
            if (!str_starts_with($range, '+')) {
                continue;
            }
            $parts = explode(',', substr($range, 1), 2);
            $start = self::number($parts[0], $row);
            $count = isset($parts[1]) ? self::number($parts[1], $row) : 1;
            for ($line = $start; $line < $start + $count; $line++) {
                $lines[$line] = true;
            }
        }
        return $lines;
    }

    private static function number(string $digits, string $row): int
    {
        if (!ctype_digit($digits)) {
            throw new \UnexpectedValueException('git diff wrote a hunk header this cannot read: ' . $row);
        }
        return intval($digits);
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, bool $mustRun = true): Process
    {
        $process = new Process(['git', ...$arguments], $this->projectDir);
        if ($mustRun) {
            return $process->mustRun();
        }
        $process->run();
        return $process;
    }
}
