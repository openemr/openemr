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
     * Writes over an earlier copy with the same name.
     *
     * @throws FilesystemException when the copy cannot be written
     */
    public function save(string $directory, string $name, string $hl7): void
    {
        $this->documents->write($this->path($directory, $name), $this->crypto->encryptForFilesystem($hl7));
    }
}
