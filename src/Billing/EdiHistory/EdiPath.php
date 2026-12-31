<?php

/**
 * File path helpers for the EDI history (edihistory) code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EdiHistory;

final class EdiPath
{
    private function __construct()
    {
    }

    /**
     * The real path of a readable file inside a directory, or null.
     *
     * Both paths are resolved with realpath(), so `..` segments and symlinks
     * are followed before the comparison and stream wrappers never match.
     * realpath() throws on a null byte, so a path with one is refused first.
     *
     * @param string $path      path of the file
     * @param string $directory directory the file must be inside, at any depth
     */
    public static function fileInDirectory(string $path, string $directory): ?string
    {
        if ($path === '' || $directory === '' || str_contains($path, "\0")) {
            return null;
        }
        $realDir = realpath($directory);
        $realPath = realpath($path);
        if ($realDir === false || $realPath === false) {
            return null;
        }
        if (!str_starts_with($realPath, rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return null;
        }
        if (!is_file($realPath) || !is_readable($realPath)) {
            return null;
        }
        return $realPath;
    }
}
