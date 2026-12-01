<?php

/**
 * Build or validate the directory the OIDC session refresh handler uses for
 * its PSR-16 filesystem cache of JWKS documents and discovery metadata.
 *
 * `temporary_files_dir` may be a shared, world-writable location such as
 * `/tmp`, so the directory must resist a local attacker (CWE-377, CWE-367,
 * CWE-732):
 *
 *   - canonicalize the base with Filesystem::readlink() so a path such as
 *     `/tmp/../etc` can't escape;
 *   - call `mkdir()` once, then `lstat()` the result and require a real
 *     directory (S_IFDIR). `lstat()` does not follow symlinks, so a symlink
 *     planted at the path is refused and there is no second check to race;
 *   - enforce 0700 on every call, so a pre-existing directory with looser
 *     permissions is tightened or rejected. `chmod()` needs ownership or
 *     root, so it doubles as the ownership check where posix is missing;
 *   - treat a concurrent create as success, since `lstat()` of a directory
 *     another request just made still reports S_IFDIR;
 *   - throw a `RuntimeException` naming the path on any other outcome.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Cache;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final readonly class OidcCacheDirectoryFactory
{
    /** Subdirectory name appended under the canonicalized base temp dir. */
    public const DIRECTORY_NAME = 'oidc_cache';

    /** Restrict permissions so only the PHP process user can read/write. */
    private const DIRECTORY_PERMISSIONS = 0o700;

    /** POSIX `S_IFMT` mask — extracts the file-type nibble from `stat['mode']`. */
    private const STAT_MODE_TYPE_MASK = 0o170000;

    /** POSIX `S_IFDIR` — value of the file-type nibble for a real directory. */
    private const STAT_MODE_DIRECTORY = 0o040000;

    /** Permission-bits mask — extracts the rwx triplets from `stat['mode']`. */
    private const STAT_MODE_PERMISSION_MASK = 0o777;

    /**
     * Validate (or create) the cache directory under `$baseTempDir`.
     * Returns the absolute, canonicalized path on success.
     *
     * @return non-empty-string The validated cache directory path.
     * @throws RuntimeException When the base doesn't resolve, the
     *   target turns out to be a symlink (or any non-directory
     *   dirent), or `mkdir` fails for a non-recoverable reason.
     */
    public function create(string $baseTempDir): string
    {
        $baseReal = (new Filesystem())->readlink($baseTempDir, canonicalize: true);
        if ($baseReal === null) {
            throw new RuntimeException(
                'temporary_files_dir does not exist or is not a directory: ' . $baseTempDir,
            );
        }

        $cacheDir = $baseReal . DIRECTORY_SEPARATOR . self::DIRECTORY_NAME;

        // Single mkdir attempt. Failure is not fatal here — the path
        // may already exist from a concurrent refresh (benign race),
        // or from a hostile pre-create (lstat below catches it). We
        // intentionally do NOT pass `recursive: true`: `readlink(canonicalize: true)`
        // above already resolved and verified the parent, so
        // there are no intermediate dirs to create, and recursive
        // mkdir has fiddly partial-failure semantics we don't need.
        @mkdir($cacheDir, self::DIRECTORY_PERMISSIONS);

        // CWE-367: TOCTOU defense. The previous shape
        // of this method had `is_link()` *before* mkdir and `is_dir()`
        // *after*, leaving a race window: an attacker could create a
        // symlink between the two checks, mkdir would EEXIST, and
        // `is_dir()` would follow the symlink and return true. We
        // now use `lstat()` which does NOT follow symlinks and tells
        // us the actual dirent type — no second check, no race.
        $stat = @lstat($cacheDir);
        if ($stat === false) {
            throw new RuntimeException(
                'Failed to create oidc_cache directory: ' . $cacheDir,
            );
        }

        if (($stat['mode'] & self::STAT_MODE_TYPE_MASK) !== self::STAT_MODE_DIRECTORY) {
            throw new RuntimeException(
                'oidc_cache path exists but is not a real directory '
                . '(possibly a symlink, regular file, or other dirent): '
                . $cacheDir,
            );
        }

        // CWE-732. The mkdir above only sets 0700 on the
        // creation path; a pre-existing directory (legacy 0755 deploy,
        // or hostile pre-create in a shared world-writable temp dir)
        // would otherwise keep its looser perms and the cache would
        // write JWKS/discovery metadata into a world-readable dir.
        // chmod() requires ownership or root — if a third user owns
        // the directory, this fails, and we throw, which is the
        // de-facto ownership check (posix_geteuid() isn't loaded in
        // this build, so we can't inspect $stat['uid'] meaningfully).
        if (($stat['mode'] & self::STAT_MODE_PERMISSION_MASK) !== self::DIRECTORY_PERMISSIONS) {
            if (!chmod($cacheDir, self::DIRECTORY_PERMISSIONS)) {
                throw new RuntimeException(
                    'oidc_cache directory has loose permissions and chmod to 0700 failed: '
                    . $cacheDir,
                );
            }
        }

        return $cacheDir;
    }
}
