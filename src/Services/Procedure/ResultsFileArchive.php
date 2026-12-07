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

use IntlChar;
use League\Flysystem\Config;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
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
     *
     * The NPI field is free text, and sites often keep a lab account ID there. Each character
     * of it that cannot be in a path segment becomes an underscore, so the lab can still import.
     */
    public static function providerDirectory(int $ppid, string $npi): string
    {
        $segment = '';
        foreach (mb_str_split(trim($npi), 1, 'UTF-8') as $char) {
            $segment .= self::fitsInSegment($char) ? $char : '_';
        }
        return $ppid . '-' . $segment;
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
        // Create missing directories 0755, as the code before this class did, so a cron user
        // and the web server user can both reach them.
        $this->documents->write(
            $path,
            $this->crypto->encryptForFilesystem($hl7),
            [Config::OPTION_DIRECTORY_VISIBILITY => Visibility::PUBLIC],
        );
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

    /**
     * Whether one character can be part of a path segment. Flysystem refuses a path holding any
     * Unicode "other" character (control, format, private use, surrogate or unassigned).
     */
    private static function fitsInSegment(string $char): bool
    {
        if ($char === '/' || $char === chr(92) || !mb_check_encoding($char, 'UTF-8')) {
            return false;
        }
        return !in_array(IntlChar::charType($char), [
            IntlChar::CHAR_CATEGORY_CONTROL_CHAR,
            IntlChar::CHAR_CATEGORY_FORMAT_CHAR,
            IntlChar::CHAR_CATEGORY_PRIVATE_USE_CHAR,
            IntlChar::CHAR_CATEGORY_SURROGATE,
            IntlChar::CHAR_CATEGORY_UNASSIGNED,
        ], true);
    }
}
