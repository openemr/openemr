<?php

/**
 * Claim Status: an encounter's claim status from its payer, in real time.
 *
 * Entry point only: the URL the Visit History billing view opens in a dialog. The page
 * itself is ClaimStatusController and templates/billing/claim_status.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusClient;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Controllers\Interface\Billing\ClaimStatusController;

$controller = new ClaimStatusController(
    new ClaimStatusRepository(ServiceContainer::getCrypto()),
    new ClaimStatusClient(ServiceContainer::getGuzzle()),
    ServiceContainer::getTwig(),
    SessionWrapperFactory::getInstance()->getActiveSession(),
    ServiceContainer::getLogger(),
);

$controller->dispatchAction(CurrentRequest::get())->send();
