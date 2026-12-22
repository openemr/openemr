<?php

/**
 * OpenPGP secure transfer (export / import) entry point.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/globals.php';

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Modules\OpenPgp\Controller\TransferController;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

$settings = OpenPgpModuleSettings::fromGlobals();
if (!$settings->isTransferEnabled()) {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

try {
    $response = TransferController::fromGlobals()->handle(CurrentRequest::get());
    $response->send();
} catch (OpenPgpCryptoException) {
    http_response_code(503);
    echo 'OpenPGP transfer unavailable.';
}
