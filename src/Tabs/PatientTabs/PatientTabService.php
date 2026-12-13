<?php

/**
 * Keeps the open patient tabs in the session, and the session's main pid and
 * encounter equal to the active tab's.
 *
 * Every change reads the tabs under the session lock (see
 * SessionUtil::updateSession()), so two requests cannot save over each
 * other's change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PatientTabService
{
    public const SESSION_KEY = 'patient_tabs';
    public const WINDOW_SESSION_KEY = 'patient_tabs_window';
    public const DEFAULT_MAX_OPEN = 4;

    /**
     * @param int $maxOpen the gbl_pt_max_open setting
     * @param \Closure(): string $newId makes an unguessable tab ID
     */
    public function __construct(
        private ClockInterface $clock,
        private int $maxOpen,
        private \Closure $newId,
    ) {
    }

    /**
     * For legacy entry points that have nowhere to inject the service from.
     */
    public static function forCurrentSite(): self
    {
        return new self(
            ServiceContainer::getClock(),
            OEGlobalsBag::getInstance()->getInt('gbl_pt_max_open', self::DEFAULT_MAX_OPEN),
            self::newTabId(...),
        );
    }

    public static function newTabId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function maxOpen(): int
    {
        return max(1, $this->maxOpen);
    }

    /**
     * Whether opening a patient who is not open yet would pass the max.
     */
    public function isFull(SessionInterface $session): bool
    {
        return count($this->current($session)->tabs) >= $this->maxOpen();
    }

    public function current(SessionInterface $session): PatientTabSet
    {
        return PatientTabSet::fromSession($session->get(self::SESSION_KEY));
    }

    /**
     * The main window in use (window-lock.js), or null before any window claimed it.
     */
    public function currentWindow(SessionInterface $session): ?string
    {
        $window = $session->get(self::WINDOW_SESSION_KEY);
        return is_string($window) && $window !== '' ? $window : null;
    }

    /**
     * Make $window the main window in use; requests from any other are refused.
     */
    public function claimWindow(string $window): void
    {
        SessionUtil::setSession(self::WINDOW_SESSION_KEY, $window);
    }

    /**
     * @throws PatientTabLimitReached
     */
    public function open(int $pid): PatientTabSet
    {
        return $this->change(fn(PatientTabSet $set): PatientTabSet => $set->open($pid, ($this->newId)(), $this->now(), $this->maxOpen), true);
    }

    /**
     * @throws UnknownPatientTab
     */
    public function activate(string $id): PatientTabSet
    {
        return $this->change(fn(PatientTabSet $set): PatientTabSet => $set->activate($id, $this->now()), true);
    }

    public function close(string $id): PatientTabSet
    {
        return $this->change(static fn(PatientTabSet $set): PatientTabSet => $set->close($id), true);
    }

    /**
     * Called when the main pid is set some other way (PatientSessionUtil::setPid()).
     *
     * The tab list, the session's pid and that patient's encounter are written
     * in one session write, so a tab switch can't land between them. A patient
     * who already has a tab gets back the encounter it kept; a new one gets 0.
     * The therapy group is left to the caller, as setPid() decides that itself.
     *
     * @throws PatientTabLimitReached when the patient is not open and the max
     *         is reached; nothing is changed, and the caller must leave the
     *         main pid as it is
     */
    public function followMainPid(int $pid): PatientTabSet
    {
        return $this->change(fn(PatientTabSet $set): PatientTabSet => $set->followMainPid($pid, ($this->newId)(), $this->now(), $this->maxOpen), true, false);
    }

    /**
     * Called after the main encounter was set some other way (EncounterSessionUtil::setEncounter()).
     */
    public function followMainEncounter(int $encounter): void
    {
        $this->change(static fn(PatientTabSet $set): PatientTabSet => $set->followMainEncounter($encounter), false);
    }

    /**
     * @param \Closure(PatientTabSet): PatientTabSet $change
     * @param bool $setMain copy the active tab's pid and encounter into the session
     * @param bool $endTherapyGroup with $setMain, close an open therapy group chart
     */
    private function change(\Closure $change, bool $setMain, bool $endTherapyGroup = true): PatientTabSet
    {
        $result = PatientTabSet::empty();
        SessionUtil::updateSession(function (SessionInterface $session) use ($change, $setMain, $endTherapyGroup, &$result): array {
            $result = $change($this->current($session));
            $set = [self::SESSION_KEY => $result->toSession()];
            if (!$setMain) {
                return [$set, []];
            }
            $active = $result->active();
            $set['pid'] = $active->pid ?? 0;
            $set['encounter'] = $active->encounter ?? 0;
            // A patient chart replaces a therapy group chart, as PatientSessionUtil::setPid() does.
            return [$set, $endTherapyGroup ? ['therapy_group'] : []];
        });
        return $result;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
