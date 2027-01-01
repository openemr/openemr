<?php

/**
 * Packs a patient report with the PDFs that could not be printed inside it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/**
 * Each instance owns a new temp file, so one export never sees another's
 * files. PHP deletes the file when the request ends, even on a fatal error.
 */
final class ReportArchive
{
    public readonly string $path;

    /** @var array<string, true> names in lowercase, because some systems unpack Scan.pdf over scan.pdf */
    private array $names = [];

    /** @throws \Symfony\Component\Filesystem\Exception\IOException when the temp file cannot be created */
    public function __construct(string $directory, private readonly Filesystem $filesystem)
    {
        $this->path = $this->filesystem->tempnam($directory, 'oer');
        register_shutdown_function($this->remove(...));
    }

    /**
     * Writes to disk on every call, so large files do not pile up in memory. A
     * name already in the archive gets a number instead of replacing that file.
     * Characters that make a path on some systems become underscores.
     *
     * @throws \RuntimeException when the file could not be added
     */
    public function add(string $name, string $content): void
    {
        $zip = new ZipArchive();
        // The first call overwrites because tempnam() leaves an empty file, which is not a valid ZIP.
        if ($zip->open($this->path, $this->names === [] ? ZipArchive::OVERWRITE : 0) !== true) {
            throw new \RuntimeException('Could not open the report archive');
        }

        $name = $this->unusedName($name);
        $added = $zip->addFromString($name, $content);
        if (!$zip->close() || !$added) {
            throw new \RuntimeException('Could not add a file to the report archive');
        }
        $this->names[mb_strtolower($name, 'UTF-8')] = true;
    }

    public function remove(): void
    {
        $this->filesystem->remove($this->path);
    }

    private function unusedName(string $name): string
    {
        // ZipArchive drops everything after a NUL, so two names could become one.
        $name = str_replace(['/', '\\', ':', chr(0)], '_', $name);
        $candidate = $name;
        for ($number = 2; isset($this->names[mb_strtolower($candidate, 'UTF-8')]); $number++) {
            $candidate = $number . '-' . $name;
        }

        return $candidate;
    }
}
