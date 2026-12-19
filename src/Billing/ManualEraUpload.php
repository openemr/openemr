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
     * @return array{existed: bool, processed: bool, digest: ?string}|null Null for an invalid archive target.
     */
    public static function archiveForSite(string $site, string $stem, string $upload): ?array
    {
        $dir = $site . '/documents/era';
        $history = $site . '/documents/edi/history/f835';
        $original = EraFilenameValidator::resolveWithinDirectory($dir, $stem, '.edi');
        $report = EraFilenameValidator::resolveWithinDirectory($dir, $stem, '.html');
        if ($original === null || $report === null) {
            return null;
        }
        $targets = [$original];
        if (is_dir($history)) {
            $copy = EraFilenameValidator::resolveWithinDirectory($history, $stem, '.835');
            if ($copy === null) {
                return null;
            }
            // ERA Posting may have authorized a replacement of the posting original.
            // An existing independent history copy is immutable. Resume only the
            // uploaded bytes that match the posting original in that case.
            if (is_link($copy) || !is_file($copy) || !is_file($original)) {
                // Publish the posting original first. A failed first link must not
                // reserve an otherwise unused filename in EDI History.
                $targets[] = $copy;
            }
        }

        $existed = is_file($original);
        $processed = is_file($report);
        return ['existed' => $existed, 'processed' => $processed, 'digest' => self::archive($upload, $targets)];
    }

    /**
     * Preserve the same parsed original at each configured archive path. A retry can
     * finish a missing copy. An existing original is never replaced.
     *
     * @phpstan-impure
     * @param list<string> $targets Paths resolved by EraFilenameValidator.
     * @return ?string SHA-256 of the archived file, or null on failure.
     */
    public static function archive(string $upload, array $targets): ?string
    {
        $digest = hash_file('sha256', $upload);
        if ($digest === false || $targets === []) {
            return null;
        }

        foreach ($targets as $target) {
            if (is_link($target) || (file_exists($target) && !self::matches($target, $digest))) {
                return null;
            }
        }
        foreach ($targets as $target) {
            if (self::matches($target, $digest)) {
                continue;
            }
            $dir = dirname($target);
            $tmp = tempnam($dir, '.era-');
            if ($tmp === false) {
                return null;
            }
            try {
                if (dirname($tmp) !== $dir || !copy($upload, $tmp) || !self::matches($tmp, $digest)) {
                    return null;
                }
                // Publish exclusively. A simultaneous upload can win with the same bytes.
                if (!@link($tmp, $target) && !self::matches($target, $digest)) {
                    return null;
                }
            } finally {
                unlink($tmp);
            }
        }
        return $digest;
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

    /**
     * Another request can publish this path between inspections.
     * @phpstan-impure
     */
    private static function matches(string $file, string $digest): bool
    {
        clearstatcache(true, $file);
        return !is_link($file) && is_file($file) && hash_file('sha256', $file) === $digest;
    }
}
