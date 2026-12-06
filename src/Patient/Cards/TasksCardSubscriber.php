<?php

/**
 * Adds the Tasks card to the patient dashboard's secondary section, for the patient in the
 * session, when the user may see the patient's tasks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Services\Globals\UserSettingsService;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class TasksCardSubscriber implements EventSubscriberInterface
{
    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [SectionEvent::EVENT_HANDLE => 'addCard'];
    }

    /** Adds the card to the secondary section; the primary one is the patient's demographics and billing. */
    public function addCard(SectionEvent $event): void
    {
        if ($event->getSection() !== 'secondary') {
            return;
        }
        $access = TaskAccess::forCurrentUser();
        if (!$access->patientTasks) {
            return;
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = $session->get('pid');
        $userId = $session->get('authUserID');
        $pid = is_numeric($pid) ? (int)$pid : 0;
        $userId = is_numeric($userId) ? (int)$userId : 0;
        $list = new TaskRepository();
        $actor = $pid > 0 ? $list->actor($userId) : null;
        if ($actor === null) {
            return;
        }
        // The secondary section's cards keep their expanded state as {card id}_expand.
        $expanded = UserSettingsService::getUserSetting(TasksCard::CARD_ID . '_expand');
        $event->addCard(new TasksCard($pid, $list, $actor, $access, ServiceContainer::getClock(), $expanded === '0'));
    }
}
