<?php

/**
 * Returns a count of due messages for current user.
 *  In 2021, added the timeout mechanism to this script.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Craig Bezuidenhout <https://www.tajemo.co.za/>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2012 tajemo.co.za <https://www.tajemo.co.za/>
 * @copyright Copyright (c) 2018-2021 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskBadge;
use OpenEMR\Task\TaskFeature;
use OpenEMR\Task\TaskRepository;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// ensure timeout has not happened
if (SessionTracker::isSessionExpired()) {
    echo json_encode(['timeoutMessage' => 'timeout']);
    exit;
}

$total_counts = [];
$other_count = [];
// if portal is enabled get various alerts
if (!empty($_POST['isPortal'])) {
    $total_counts = GetPortalAlertCounts();
}

if (!empty($_POST['isServicesOther'])) {
    $other_count = GetServiceOtherCounts();
    $total_counts = array_merge($total_counts, $other_count);
}
//Collect number of due reminders
$dueReminders = GetDueReminderCount(5, (new DateTimeImmutable('today'))->getTimestamp());
//Collect number of active messages
$activeMessages = getPnotesByUser("1", "no", $session->get('authUser'), true);
// Below for Message Button count display.
$totalNumber = $dueReminders + $activeMessages;
$total_counts['reminderText'] = ($totalNumber > 0 ? text((string)$totalNumber) : '');
// The Tasks button: open tasks in the user's inbox, and whether any is overdue. A failure here (a
// database not yet upgraded to the task tables, say) leaves out only the Tasks count.
$authUserId = $session->get('authUserID');
// Turned off in Administration > Config > Features > Disable Tasks: an empty count, so a button
// that showed one before the setting changed clears without a reload.
if (!TaskFeature::isOn(OEGlobalsBag::getInstance())) {
    $total_counts += ['taskCount' => '', 'taskOverdue' => false];
} else {
    try {
        $total_counts += (new TaskBadge(new TaskRepository(), ServiceContainer::getClock()))
            ->forUser(is_numeric($authUserId) ? (int)$authUserId : 0, TaskAccess::forCurrentUser());
    } catch (SqlQueryException $e) {
        ServiceContainer::getLogger()->error('Tasks: the task count could not be read', ['exception' => $e]);
    }
}

// Background repeater requests include skip_timeout_reset=1, so this read does
// not extend the session. An unavailable tracker value is deliberately omitted
// rather than being interpreted as an expired session.
$sessionSecondsRemaining = SessionTracker::getSessionSecondsRemaining();
if ($sessionSecondsRemaining !== null) {
    $total_counts['sessionSecondsRemaining'] = $sessionSecondsRemaining;
}

echo json_encode($total_counts);
