<?php

/**
 * Prepare a manually uploaded ERA for review.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class ManualEraUpload
{
    /**
     * Keep a private copy open while the native parsers reopen its pathname.
     *
     * @return array{path: string, stream: resource}|null Keep the handle until parsing finishes.
     */
    public static function openReviewedCopy(string $path, string $digest): ?array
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
                if (
                    stream_copy_to_stream($input, $copy) !== false
                    && fflush($copy)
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
