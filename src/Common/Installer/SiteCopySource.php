<?php

/**
 * Validate the source site before copying a new site directory.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Installer;

final class SiteCopySource
{
    public static function validationError(string $sourceSiteId, string $sitesBase): ?string
    {
        if ($sourceSiteId === '') {
            return 'A source site is required to create a new site directory.';
        }

        // A site ID names one child, never the sites directory or a path through it.
        if (trim($sourceSiteId, '. ') === '' || strpbrk($sourceSiteId, "/\\") !== false || str_contains($sourceSiteId, "\0")) {
            return 'Invalid source site ID.';
        }

        $base = realpath($sitesBase);
        if ($base !== false && realpath($base . '/' . $sourceSiteId) === $base) {
            return 'The source site cannot be the sites directory.';
        }

        return null;
    }
}
