<?php

/**
 * Adds the Tasks card to the patient dashboard's primary section, for the patient in the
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

use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskList;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class TasksCardSubscriber implements EventSubscriberInterface
{
    /**
     * The session, access and settings are read when a card is drawn, not when the subscriber is
     * registered, which happens before anyone has signed in.
     *
     * @param \Closure(): SessionInterface $session the signed-in user's session
     * @param \Closure(): TaskAccess $access the signed-in user's task access
     * @param \Closure(string): mixed $userSetting one of the signed-in user's settings, by name
     * @param ?\Closure(): bool $enabled whether tasks are turned on (TaskFeature); always, when not given
     */
    public function __construct(
        private TaskList $list,
        private ClockInterface $clock,
        private \Closure $session,
        private \Closure $access,
        private \Closure $userSetting,
        private ?\Closure $enabled = null,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [SectionEvent::EVENT_HANDLE => 'addCard'];
    }

    /** Adds the card to the primary section, the wide column; the dashboard draws it last there, above Messages. */
    public function addCard(SectionEvent $event): void
    {
        if ($event->getSection() !== 'primary' || ($this->enabled !== null && !($this->enabled)())) {
            return;
        }
        $access = ($this->access)();
        if (!$access->patientTasks) {
            return;
        }
        $session = ($this->session)();
        $pid = $session->get('pid');
        $userId = $session->get('authUserID');
        $pid = is_numeric($pid) ? (int)$pid : 0;
        $userId = is_numeric($userId) ? (int)$userId : 0;
        $actor = $pid > 0 ? $this->list->actor($userId) : null;
        if ($actor === null) {
            return;
        }
        // Kept under the name the card's body has (TasksCard::EXPAND_SETTING), as the dashboard saves it.
        $expanded = ($this->userSetting)(TasksCard::EXPAND_SETTING);
        $event->addCard(new TasksCard($pid, $this->list, $actor, $access, $this->clock, $expanded === '0'));
    }
}
