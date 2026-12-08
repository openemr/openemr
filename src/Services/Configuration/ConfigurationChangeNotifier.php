<?php

/**
 * Dispatches the configuration-saved events (OpenEMR\Events\Configuration) for the
 * administration pages that save pick lists, global settings, layouts and clinical
 * decision rules, attributed to the user who saved.
 *
 * Callers check isListening() before doing extra work for an event, such as reading
 * a list's rows before the save, so a site with no listener does no more than it
 * did before these events existed.
 *
 *     $notifier = ConfigurationChangeNotifier::forLegacyRequest($session);
 *     // ... write the layout ...
 *     $notifier->layoutSaved('LBFvitals');
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Configuration;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Configuration\ClinicalRuleSavedEvent;
use OpenEMR\Events\Configuration\GlobalsSavedEvent;
use OpenEMR\Events\Configuration\LayoutSavedEvent;
use OpenEMR\Events\Configuration\ListOptionsSavedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class ConfigurationChangeNotifier
{
    /**
     * @param ?EventDispatcherInterface $dispatcher the kernel's dispatcher; null dispatches nothing
     * @param ?int                      $userId     users.id of who is saving, null when unknown
     */
    public function __construct(
        private ?EventDispatcherInterface $dispatcher,
        private ?int $userId,
    ) {
    }

    /**
     * A notifier for a legacy entry script or controller that has no injected
     * dispatcher: the kernel's dispatcher (none when there is no kernel) and the
     * session's authenticated user. A transitional seam; classes that can take a
     * dispatcher and user through their constructor should construct one directly.
     */
    public static function forLegacyRequest(SessionInterface $session): self
    {
        $globals = OEGlobalsBag::getInstance();
        $dispatcher = $globals->hasKernel() ? $globals->getKernel()->getEventDispatcher() : null;
        return new self($dispatcher, self::userIdFromSession($session->get('authUserID')));
    }

    /**
     * The users.id held in the session's authUserID, or null when it is not a
     * positive whole number.
     */
    public static function userIdFromSession(mixed $authUserId): ?int
    {
        if (is_int($authUserId)) {
            return $authUserId > 0 ? $authUserId : null;
        }
        if (is_string($authUserId) && ctype_digit($authUserId)) {
            $id = (int) $authUserId;
            return $id > 0 ? $id : null;
        }
        return null;
    }

    /**
     * Whether anything listens for the named event.
     */
    public function isListening(string $eventName): bool
    {
        return $this->dispatcher !== null && $this->dispatcher->hasListeners($eventName);
    }

    /**
     * Dispatch ListOptionsSavedEvent for a saved list.
     *
     * @param array<string, array<string, ?string>> $before the list's rows before the save, by option_id
     * @param array<string, array<string, ?string>> $after  the list's rows after the save, by option_id
     */
    public function listOptionsSaved(string $listId, array $before, array $after): void
    {
        if (!$this->isListening(ListOptionsSavedEvent::EVENT_NAME)) {
            return;
        }
        $this->dispatcher?->dispatch(
            new ListOptionsSavedEvent($listId, $before, $after, $this->userId),
            ListOptionsSavedEvent::EVENT_NAME
        );
    }

    /**
     * Dispatch GlobalsSavedEvent for the changed settings; nothing when none changed.
     *
     * @param array<string, array{old: ?string, new: ?string}> $changes
     */
    public function globalsSaved(array $changes): void
    {
        if ($changes === [] || !$this->isListening(GlobalsSavedEvent::EVENT_NAME)) {
            return;
        }
        $this->dispatcher?->dispatch(
            new GlobalsSavedEvent($changes, $this->userId),
            GlobalsSavedEvent::EVENT_NAME
        );
    }

    /**
     * Dispatch LayoutSavedEvent for a changed layout.
     */
    public function layoutSaved(string $formId): void
    {
        if (!$this->isListening(LayoutSavedEvent::EVENT_NAME)) {
            return;
        }
        $this->dispatcher?->dispatch(
            new LayoutSavedEvent($formId, $this->userId),
            LayoutSavedEvent::EVENT_NAME
        );
    }

    /**
     * Dispatch ClinicalRuleSavedEvent for a changed rule.
     */
    public function clinicalRuleSaved(string $ruleId): void
    {
        if (!$this->isListening(ClinicalRuleSavedEvent::EVENT_NAME)) {
            return;
        }
        $this->dispatcher?->dispatch(
            new ClinicalRuleSavedEvent($ruleId, $this->userId),
            ClinicalRuleSavedEvent::EVENT_NAME
        );
    }
}
