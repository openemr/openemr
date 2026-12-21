<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class ManualEraUpload
{
    /**
     * Keep partial parses out of both archives and the manual check selector.
     *
     * @return array{path:string, stream:resource, digest:string}|null
     */
    public static function archiveParsed(string $upload, ?string $parseResult, int $claimCount, string $original, ?string $history): ?array
    {
        if ($parseResult !== '' || $claimCount < 1) {
            return null;
        }
        $digest = hash_file('sha256', $upload);
        if (!is_string($digest) || is_link($original) || (file_exists($original)
            && (!is_file($original) || hash_file('sha256', $original) !== $digest))) {
            return null;
        }
        $copy = self::openReviewedCopy($upload, $digest);
        if ($copy === null) {
            return null;
        }
        if (($history !== null && !self::archiveReviewedCopy($copy['path'], $history, $digest))
            || !self::archiveReviewedCopy($copy['path'], $original, $digest)) {
            fclose($copy['stream']);
            return null;
        }
        return $copy + ['digest' => $digest];
    }

    /** Publish complete verified bytes without replacing a different remittance. */
    public static function archiveReviewedCopy(string $source, string $destination, string $digest): bool
    {
        if (is_link($destination)) {
            return false;
        }
        if (is_file($destination)) {
            return hash_file('sha256', $destination) === $digest;
        }
        $directory = dirname($destination);
        $staging = tempnam($directory, '.era-');
        if ($staging === false) {
            return false;
        }
        try {
            if (dirname($staging) !== realpath($directory) || !copy($source, $staging)
                || hash_file('sha256', $staging) !== $digest) {
                return false;
            }
            // link() cannot replace an existing name. A concurrent identical upload is safe.
            return link($staging, $destination)
                || (!is_link($destination) && is_file($destination) && hash_file('sha256', $destination) === $digest);
        } finally {
            unlink($staging);
        }
    }

    /**
     * Keep a private copy open while the native parsers reopen its pathname.
     *
     * @return array{path: string, stream: resource}|null Keep the handle until parsing finishes.
     */
    public static function openReviewedCopy(string $path, string $digest)
    {
        if (strlen($digest) !== 64 || !ctype_xdigit($digest) || !is_file($path) || is_link($path)) {
            return null;
        }
        $copy = tmpfile();
        if ($copy === false) {
            return null;
        }
        $copyPath = stream_get_meta_data($copy)['uri'] ?? null;
        if ($copyPath === null) {
            fclose($copy);
            return null;
        }
        $input = fopen($path, 'rb');
        if ($input !== false) {
            try {
                if (stream_copy_to_stream($input, $copy) !== false && fflush($copy)
                    && hash_file('sha256', $copyPath) === $digest
                ) {
                    return ['path' => $copyPath, 'stream' => $copy];
                }
            } finally {
                fclose($input);
            }
        }
        fclose($copy);
        return null;
    }
}
