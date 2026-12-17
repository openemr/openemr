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
     * Preserve the same parsed original at each configured archive path. A retry can
     * finish a missing copy. An existing original is never replaced.
     *
     * @param non-empty-list<string> $targets Paths resolved by EraFilenameValidator.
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

    private static function matches(string $file, string $digest): bool
    {
        clearstatcache(true, $file);
        return !is_link($file) && is_file($file) && hash_file('sha256', $file) === $digest;
    }
}
