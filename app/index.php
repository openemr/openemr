<?php

/**
 * Entry point for routed core pages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Common\Forms\CoreFormToPortalUtility;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\StatementEntry;

require_once dirname(__DIR__) . '/vendor/autoload.php';
$routedRequest = CurrentRequest::get();
// The session cookie path needs the web root, which globals.php sets later.
OEGlobalsBag::getInstance()->set('web_root', StatementEntry::webRoot($routedRequest, dirname(__DIR__)));
$patientPortalSession = CoreFormToPortalUtility::isPatientPortalSession($routedRequest->query->all());
if ($patientPortalSession) {
    $session = SessionWrapperFactory::getInstance()->getPortalSession();
    $ignoreAuth_onsite_portal = true;
} else {
    $session = SessionWrapperFactory::getInstance()->getCoreSession();
}

require_once dirname(__DIR__) . '/interface/globals.php';
StatementEntry::dispatch(CurrentRequest::get(), OEGlobalsBag::getInstance()->getWebRoot(), $patientPortalSession);
