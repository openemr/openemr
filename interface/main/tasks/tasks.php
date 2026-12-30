<?php

/**
 * Tasks: the clinical task list (#15721).
 *
 * Entry point only: the URL the Tasks menu item, the tab bar badge and the patient dashboard's
 * Tasks card load. The page itself is TaskListController and templates/tasks/task_list.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../../globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Controllers\Interface\Task\TaskListController;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PatientFlags\AclFlagAccess;
use OpenEMR\Services\TaskService;
use OpenEMR\Task\NamedTaskSettingsLock;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskFeature;
use OpenEMR\Task\TaskManager;
use OpenEMR\Task\TaskRepository;
use OpenEMR\Task\TaskSourceRepository;

$list = new TaskRepository();
$controller = new TaskListController(
    $list,
    new TaskManager(new TaskService(), $list, OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(), ServiceContainer::getClock(), ServiceContainer::getLogger()),
    $list,
    new TaskSourceRepository($list),
    $list,
    ServiceContainer::getTwig(),
    SessionWrapperFactory::getInstance()->getActiveSession(),
    ServiceContainer::getClock(),
    TaskAccess::forCurrentUser(),
    ServiceContainer::getLogger(),
    new NamedTaskSettingsLock(),
    TaskFeature::isOn(OEGlobalsBag::getInstance()),
    // A flag task's panel shows its flag only to who may see patient flags, as the card and badges do.
    AclMain::aclCheckCore('patients', 'flags') ? new AclFlagAccess() : null,
    // The practice's flag answers: both checks Patient Flags administration makes, to see and to change.
    AclMain::aclCheckCore('admin', 'practice') && AclMain::aclCheckCore('admin', 'practice', '', 'write'),
);

$controller->dispatchAction(CurrentRequest::get())->send();
