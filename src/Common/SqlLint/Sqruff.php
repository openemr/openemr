<?php

/**
 * Runs the sqruff SQL linter over a batch of SQL strings
 *
 * Each string goes to sqruff as its own file in a scratch directory, so one
 * process handles the whole batch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

use OpenEMR\Common\Utils\Json;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;
use Webmozart\Assert\Assert;

final readonly class Sqruff
{
    /**
     * @param string $binary the sqruff executable, by name or absolute path; it runs in a scratch directory
     * @param string $configFile the absolute path of the .sqruff file; sqruff ignores any other configuration
     */
    public function __construct(
        private string $binary,
        private string $configFile,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @param list<string> $sqls
     * @return list<list<Violation>> the violations of each string, in order
     */
    public function lint(array $sqls): array
    {
        return $this->inScratchDir($sqls, fn(string $dir, array $files): array => $this->lintFiles($dir, $files));
    }

    /**
     * @param list<string> $sqls
     * @return list<string> each string as sqruff fixed it, or unchanged when sqruff cannot parse it
     */
    public function fix(array $sqls): array
    {
        return $this->inScratchDir($sqls, function (string $dir, array $files): array {
            // sqruff exits 1 whether or not it fixed everything; the caller lints the result.
            $this->process($dir, ['fix', '-f', 'none', '.'])->run();
            return array_map(
                fn(string $file): string => $this->stripFinalNewline($this->filesystem->readFile($file)),
                $files,
            );
        });
    }

    /**
     * @template T
     * @param list<string> $sqls
     * @param callable(string, list<string>): list<T> $work given the directory and the file holding each string
     * @return list<T>
     */
    private function inScratchDir(array $sqls, callable $work): array
    {
        if ($sqls === []) {
            return [];
        }
        $dir = Path::join(sys_get_temp_dir(), uniqid('sql-lint-', true));
        $this->filesystem->mkdir($dir, 0700);
        try {
            $files = [];
            foreach ($sqls as $index => $sql) {
                // sqruff wants each file to end in a newline (LT12); fix() strips it again.
                $file = Path::join($dir, sprintf('%05d.sql', $index));
                $this->filesystem->dumpFile($file, $sql . "\n");
                $files[] = $file;
            }
            return $work($dir, $files);
        } finally {
            $this->filesystem->remove($dir);
        }
    }

    /**
     * @param list<string> $files
     * @return list<list<Violation>>
     */
    private function lintFiles(string $dir, array $files): array
    {
        $process = $this->process($dir, ['lint', '-f', 'json', '--parsing-errors', '.']);
        // sqruff exits 1 for violations and for its own errors alike, so judge by the output.
        $process->run();
        try {
            $report = Json::decode($process->getOutput());
        } catch (\JsonException $e) {
            throw new \RuntimeException('sqruff did not report JSON: ' . $process->getErrorOutput(), 0, $e);
        }
        Assert::isArray($report, 'sqruff reported %s instead of an object of files.');

        $byFile = [];
        foreach ($report as $path => $findings) {
            Assert::string($path);
            Assert::isList($findings, 'sqruff reported %s instead of a list of findings.');
            $byFile[Path::canonicalize(Path::makeAbsolute($path, $dir))] = array_map($this->violation(...), $findings);
        }
        return array_map(
            static fn(string $file): array => $byFile[Path::canonicalize($file)] ?? throw new \RuntimeException('sqruff did not report on ' . $file),
            $files,
        );
    }

    private function violation(mixed $finding): Violation
    {
        Assert::isArray($finding);
        $range = $finding['range'] ?? null;
        Assert::isArray($range);
        $start = $range['start'] ?? null;
        Assert::isArray($start);
        $line = $start['line'] ?? null;
        $column = $start['character'] ?? null;
        $code = $finding['code'] ?? null;
        $message = $finding['message'] ?? null;
        Assert::integer($line);
        Assert::integer($column);
        Assert::nullOrString($code);
        Assert::string($message);
        return new Violation($line, $column, $code, $message);
    }

    /**
     * @param list<string> $arguments
     */
    private function process(string $dir, array $arguments): Process
    {
        $process = new Process([$this->binary, ...$arguments, '--ignore-local-config', '--config', $this->configFile], $dir);
        // Recovering from a parse error in sql/database.sql takes sqruff minutes, past Process's 60-second default.
        return $process->setTimeout(null);
    }

    private function stripFinalNewline(string $text): string
    {
        return str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;
    }
}
