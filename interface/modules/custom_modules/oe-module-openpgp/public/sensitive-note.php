<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/globals.php';

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Modules\OpenPgp\Controller\SmartcardController;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

$settings = OpenPgpModuleSettings::fromGlobals();
if (!$settings->isSensitiveNotesEnabled()) {
    http_response_code(404);
    exit;
}

SmartcardController::fromGlobals()->sensitiveNote(CurrentRequest::get())->send();
