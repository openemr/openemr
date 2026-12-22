<?php

/**
 * Total Schedule: the appointments of a range of dates and of the providers chosen, opened in
 * its own tab from the calendar's header.
 *
 * Entry point only. The page is TotalScheduleController and
 * templates/calendar/schedule/total.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../../globals.php');

use OpenEMR\Appointment\Schedule\ScheduleFacilityLimit;
use OpenEMR\Appointment\Schedule\ScheduleLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Controllers\Interface\Calendar\DailyScheduleController;
use OpenEMR\Controllers\Interface\Calendar\TotalScheduleController;
use OpenEMR\Core\OEGlobalsBag;

$globals = OEGlobalsBag::getInstance();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
(new TotalScheduleController(
    // Only the providers the calendar would offer: its own facility rule.
    new ScheduleLoader(facilityUserId: ScheduleFacilityLimit::userId(
        $session,
        $globals->getBoolean('restrict_user_facility'),
    )),
    ServiceContainer::getTwig(),
    ServiceContainer::getClock(),
    $globals->getBoolean(DailyScheduleController::SWITCH_GLOBAL),
    AclMain::aclCheckCore('patients', 'appt'),
    AclMain::aclCheckCore('patients', 'demo'),
    // As the calendar's change endpoint (index.php) allows.
    AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome']),
    $globals->getInt('time_display_format') === 1,
    $globals->getInt(TotalScheduleController::DEFAULT_DAYS_GLOBAL, TotalScheduleController::DEFAULT_DAYS),
    $globals->getInt(TotalScheduleController::MAX_DAYS_GLOBAL, TotalScheduleController::MAX_DAYS),
    CsrfUtils::collectCsrfToken($session),
))->show(CurrentRequest::get())->send();
