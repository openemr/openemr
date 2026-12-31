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
// Keep the boundary-safe web root consistent for session setup, bootstrap, and dispatch
// (e.g. a sibling Alias such as /var/www/html-openemr beside /var/www/html).
$statementWebRoot = StatementEntry::webRoot($routedRequest, dirname(__DIR__));
OEGlobalsBag::getInstance()->set('web_root', $statementWebRoot);
$patientPortalSession = CoreFormToPortalUtility::isPatientPortalSession($routedRequest->query->all());
if ($patientPortalSession) {
    $session = SessionWrapperFactory::getInstance()->getPortalSession();
    $ignoreAuth_onsite_portal = true;
} else {
    $session = SessionWrapperFactory::getInstance()->getCoreSession();
}

require_once dirname(__DIR__) . '/interface/globals.php';
if (OEGlobalsBag::getInstance()->getWebRoot() !== $statementWebRoot) {
    OEGlobalsBag::getInstance()->set('web_root', $statementWebRoot);
}
StatementEntry::dispatch(CurrentRequest::get(), $statementWebRoot, $patientPortalSession);
