<?php

/**
 * The archive copy of each lab results file, kept in the site's documents.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToWriteFile;
use OpenEMR\Common\Crypto\CryptoInterface;

final readonly class ResultsFileArchive
{
    private const ROOT = 'procedure_results';

    /**
     * @param FilesystemOperator $documents the site's documents storage
     */
    public function __construct(
        private FilesystemOperator $documents,
        private CryptoInterface $crypto,
    ) {
    }

    /**
     * The name of the directory that holds one procedure provider's files.
     */
    public static function providerDirectory(int $ppid, string $npi): string
    {
        return $ppid . '-' . $npi;
    }

    /**
     * Where a results file is kept, relative to the documents storage.
     */
    public function path(string $directory, string $name): string
    {
        return self::ROOT . '/' . $directory . '/' . $name;
    }

    /**
     * Keep a copy of a results file, encrypted when drive encryption is on.
     *
     * Writes over an earlier copy with the same name. The name comes from the lab or its file
     * drop, so the directory and name must each be one path segment: otherwise a name could
     * reach another provider's directory or leave procedure_results/.
     *
     * @throws FilesystemException when either is not one path segment, or the copy cannot be written
     */
    public function save(string $directory, string $name, string $hl7): void
    {
        $path = $this->path($directory, $name);
        if (!self::isSegment($directory) || !self::isSegment($name)) {
            throw UnableToWriteFile::atLocation($path, 'The directory and name must each be one path segment.');
        }
        $this->documents->write($path, $this->crypto->encryptForFilesystem($hl7));
    }

    /**
     * Whether the text is one non-empty path segment. Flysystem reads a backslash, chr(92),
     * as a separator too.
     */
    private static function isSegment(string $text): bool
    {
        return !in_array($text, ['', '.', '..'], true)
            && !str_contains($text, '/')
            && !str_contains($text, chr(92));
    }
}
