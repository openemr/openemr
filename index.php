<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;

/**
 * Set the site ID if required.
 *
 * This must be done before any database access is attempted.
 * Use an IIFE to ensure no variables leak.
 */
require_once __DIR__ . '/vendor/autoload.php';

if (
    \OpenEMR\Services\LBF\StatementEntry::isRootFallback(
        \OpenEMR\Common\Http\CurrentRequest::get(),
        __DIR__
    )
) {
    \OpenEMR\Services\LBF\StatementEntry::restoreRootFallbackQuery(
        \OpenEMR\Common\Http\CurrentRequest::get()
    );
    require __DIR__ . '/app/index.php';
    return;
}

(function (): void {
    // Any directory name in sites that contains a sqlconf.php can be a site id.
    $sites_dirs = glob('sites/*', GLOB_ONLYDIR) ?: [];
    $valid_site_ids = array_map(
        basename(...),
        array_filter($sites_dirs, fn($d): bool => is_file("{$d}/sqlconf.php"))
    );

    switch (count($valid_site_ids)) {
        case 0:
            throw new RuntimeException('No valid sites found');
        // Often there's only one valid request id, so we can ignore input.
        case 1:
            $site_id = $valid_site_ids[0];
            break;
        default:
            $site_id = InputString::of(CurrentRequest::get()->query, 'site') ?: (CurrentRequest::get()->headers->get('Host') ?: 'default');
            if (!in_array($site_id, $valid_site_ids, true)) {
                throw new RuntimeException('Invalid site id');
            };
    }
    \OpenEMR\Core\OEGlobalsBag::getInstance()->set('OE_SITE_DIR', __DIR__ . "/sites/{$site_id}");
    $isInstalled = \OpenEMR\BC\ServiceContainer::getSiteInstallState()->isInstalled;
    header('Location: ' . ($isInstalled ? 'interface/login/login.php' : 'setup.php') . '?' . QueryString::build(['site' => $site_id]));
})();
