<?php

/**
 * OpenPGP key registry admin entry point.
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
use OpenEMR\Modules\OpenPgp\Controller\KeyRegistryController;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use Symfony\Component\HttpFoundation\Response;

try {
    $response = KeyRegistryController::fromGlobals()->handle(CurrentRequest::get());
    $response->send();
} catch (OpenPgpCryptoException) {
    (new Response('OpenPGP key registry unavailable.', Response::HTTP_SERVICE_UNAVAILABLE))->send();
}
