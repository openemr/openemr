<?php

/**
 * Reads CSV rows from an open stream.
 *
 * fgetcsv() returns false at end of file, and also when a final newline is
 * the last thing left to read. Loops written as "while (!feof(...))" then
 * pass false to count() and throw a TypeError. This reader stops on false
 * and never yields it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

final class CsvRowReader
{
    /**
     * @param resource $handle An open stream, positioned where reading should start
     * @param int<0, max> $length Longest line to read, as for fgetcsv()
     * @return \Generator<int, array<int, string|null>>
     */
    public static function rows($handle, int $length = 1024): \Generator
    {
        // The escape argument is passed explicitly: PHP warns when it is left to its default.
        while (($row = fgetcsv($handle, $length, ',', '"', '\\')) !== false) {
            yield $row;
        }
    }
}
