<?php

/**
 * Validate the source site before copying a new site directory.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Installer;

final class SiteCopySource
{
    public static function validationError(string $sourceSiteId): ?string
    {
        // An empty ID would copy the entire sites directory into its own child.
        return $sourceSiteId === '' ? 'A source site is required to create a new site directory.' : null;
    }
}
