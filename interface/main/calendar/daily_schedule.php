<?php

/**
 * Daily Schedule: one provider's appointments on one date, opened in its own tab from the
 * calendar's day view.
 *
 * Entry point only. The page is DailyScheduleController and
 * templates/calendar/schedule/daily.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../../globals.php');

use OpenEMR\Appointment\Schedule\ScheduleLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Controllers\Interface\Calendar\DailyScheduleController;
use OpenEMR\Core\OEGlobalsBag;

$globals = OEGlobalsBag::getInstance();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$userId = $session->get('authUserID');
$userId = is_int($userId) ? $userId : (is_string($userId) && ctype_digit($userId) ? (int) $userId : 0);
// Only the providers the calendar would offer: its own facility rule (index.php).
$limitFacilities = !in_array($session->get('userauthorized'), [1, '1'], true)
    && $globals->getBoolean('restrict_user_facility');
(new DailyScheduleController(
    new ScheduleLoader(facilityUserId: $limitFacilities ? $userId : null),
    ServiceContainer::getTwig(),
    $globals->getBoolean(DailyScheduleController::SWITCH_GLOBAL),
    AclMain::aclCheckCore('patients', 'appt'),
    AclMain::aclCheckCore('patients', 'demo'),
    // As the calendar's change endpoint (index.php) allows.
    AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome']),
    $globals->getInt('time_display_format') === 1,
    CsrfUtils::collectCsrfToken($session),
))->show(CurrentRequest::get())->send();
