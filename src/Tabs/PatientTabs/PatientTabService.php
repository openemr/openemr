<?php

/**
 * Keeps the open patient tabs in the session, and the session's main pid and
 * encounter equal to the active tab's.
 *
 * Every change reads and writes the tabs in one reopened session write
 * (SessionUtil::updateSession()). With a session handler that locks (file
 * sessions, LockingRedisSessionHandler) two requests cannot save over each
 * other's change; without one they can. So which patient a write goes to
 * must not rest on this (docs/multi-patient-tabs.md, "No reliance on the
 * session lock"), and the tabs are to move to the database.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDemographics\ViewEvent;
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
     * @param \Closure(int): bool $mayView whether the user may open this patient's chart; see
     *        mayViewByEvent(). Asked before a patient gets a tab, whichever way it is opened.
     * @param \Closure(int): ?int $encounterPatient the patient an encounter belongs to, or null
     *        when there is no such encounter; see encounterPatientFromDatabase()
     * @param bool $multiple the gbl_multi_patient_tabs setting: when off, one patient is open at
     *        a time, and opening another replaces it (PatientTabSet::openAlone())
     */
    public function __construct(
        private ClockInterface $clock,
        private int $maxOpen,
        private \Closure $newId,
        private \Closure $mayView,
        private \Closure $encounterPatient,
        private bool $multiple = true,
    ) {
    }

    /**
     * For legacy entry points that have nowhere to inject the service from.
     */
    public static function forCurrentSite(): self
    {
        return new self(
            ServiceContainer::getClock(),
            self::maxOpenOnThisSite(),
            self::newTabId(...),
            self::mayViewByEvent(...),
            self::encounterPatientFromDatabase(...),
            self::multipleOnThisSite(),
        );
    }

    /**
     * Whether Multiple Patient Tabs (gbl_multi_patient_tabs, UI/UX Enhancements) is on. Off by
     * default: one patient at a time, as before patient tabs.
     */
    public static function multipleOnThisSite(): bool
    {
        return OEGlobalsBag::getInstance()->getBoolean('gbl_multi_patient_tabs');
    }

    /**
     * The most patients a user may keep open: gbl_pt_max_open, or 1 with Multiple Patient Tabs off.
     */
    public static function maxOpenOnThisSite(): int
    {
        return self::multipleOnThisSite() ? OEGlobalsBag::getInstance()->getInt('gbl_pt_max_open', self::DEFAULT_MAX_OPEN) : 1;
    }

    public static function encounterPatientFromDatabase(int $encounter): ?int
    {
        $pid = QueryUtils::fetchSingleValue('SELECT pid FROM form_encounter WHERE encounter = ?', 'pid', [$encounter]);
        return is_numeric($pid) ? (int) $pid : null;
    }

    /**
     * The dashboard's patient check (interface/patient_file/summary/demographics.php):
     * listeners of ViewEvent, such as the PatientFilter module, may refuse a patient.
     */
    public static function mayViewByEvent(int $pid): bool
    {
        $event = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(new ViewEvent($pid), ViewEvent::EVENT_HANDLE);
        return $event->authorized();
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
     * Whether opening a patient who is not open yet would pass the max. Never with Multiple
     * Patient Tabs off: the new patient replaces the one open.
     */
    public function isFull(SessionInterface $session): bool
    {
        return $this->multiple && count($this->current($session)->tabs) >= $this->maxOpen();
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
     * @throws PatientNotViewable
     * @throws PatientTabLimitReached
     */
    public function open(int $pid): PatientTabSet
    {
        return $this->change(fn(PatientTabSet $set): PatientTabSet => $this->multiple
            ? $set->open($this->viewable($pid), ($this->newId)(), $this->now(), $this->maxOpen)
            : $set->openAlone($this->viewable($pid), ($this->newId)(), $this->now()), true);
    }

    /**
     * @throws PatientNotViewable
     * @throws UnknownPatientTab
     */
    public function activate(string $id): PatientTabSet
    {
        return $this->change(function (PatientTabSet $set) use ($id): PatientTabSet {
            $tab = $set->find($id) ?? throw new UnknownPatientTab();
            $this->viewable($tab->pid);
            return $set->activate($id, $this->now());
        }, true);
    }

    /**
     * Close a patient tab. Closing the shown patient's clears the session's patient, as
     * showing no patient does; closing another leaves the session's patient, encounter and
     * therapy group as they are.
     */
    public function close(string $id): PatientTabSet
    {
        return $this->change(static fn(PatientTabSet $set): PatientTabSet => $set->close($id), true, $id);
    }

    /**
     * Show no patient: the open patients stay open, and the session's pid and
     * encounter are cleared, so no page acts on a patient until one is picked.
     */
    public function showNone(): PatientTabSet
    {
        return $this->change(static fn(PatientTabSet $set): PatientTabSet => $set->showNone(), true);
    }

    /**
     * Called when the main pid is set some other way (PatientSessionUtil::setPid()).
     *
     * The tab list, the session's pid and that patient's encounter are written
     * in one session write; with a session handler that locks, a tab switch
     * can't land between them. A patient
     * who already has a tab gets back the encounter it kept; a new one gets 0.
     * An open therapy group chart is closed in the same write when a patient was set
     * before (as setPid() always did), so a group picked by a request that lands just
     * after is kept.
     *
     * The same patient again keeps the session's encounter (the tab takes it), as a
     * page may have set the encounter without telling the tabs.
     *
     * @throws PatientNotViewable when the patient is not open and the user may not view them
     * @throws PatientTabLimitReached when the patient is not open and the max
     *         is reached; nothing is changed, and the caller must leave the
     *         main pid as it is
     */
    public function followMainPid(int $pid): PatientTabSet
    {
        $result = PatientTabSet::empty();
        SessionUtil::updateSession(function (SessionInterface $session) use ($pid, &$result): array {
            $before = $this->current($session);
            $set = $before->followMainPid($pid > 0 ? $this->viewable($pid) : $pid, ($this->newId)(), $this->now(), $this->maxOpen, !$this->multiple);
            $sessionPid = $session->get('pid');
            $samePatient = $pid > 0 && is_numeric($sessionPid) && (int) $sessionPid === $pid;
            if ($samePatient) {
                $encounter = $session->get('encounter');
                $set = $set->followMainEncounter(is_numeric($encounter) ? (int) $encounter : 0);
            }
            $result = $set;
            $active = $set->active();
            $values = [self::SESSION_KEY => $set->toSession(), 'pid' => $active->pid ?? 0];
            if (!$samePatient) {
                $values['encounter'] = $active->encounter ?? 0;
            }
            // A patient chart replaces a therapy group chart, decided from the session as read
            // under this write.
            $unset = is_numeric($sessionPid) && (int) $sessionPid !== 0 && $session->get('therapy_group') !== null ? ['therapy_group'] : [];
            return [$values, $unset];
        });
        return $result;
    }

    /**
     * $pid, when the user may view them. Asked every time, also for a patient already
     * open, as what a user may view can change while a tab is open.
     *
     * @throws PatientNotViewable
     */
    private function viewable(int $pid): int
    {
        if (!($this->mayView)($pid)) {
            throw new PatientNotViewable();
        }
        return $pid;
    }

    /**
     * Make $encounter the session's encounter (EncounterSessionUtil::setEncounter()), for
     * the request's patient $pid. The session's encounter and the active tab's are written in
     * one session write, and only while the session's patient is still $pid: a patient switch
     * that lands while the request runs makes this refuse (nothing is written), instead of
     * giving one patient's encounter to another. That check holds only with a session handler that locks; it is
     * removed when the tabs move to the database and requests carry their patient (see
     * docs/multi-patient-tabs.md, "No reliance on the session lock"). The check that the
     * encounter is the patient's does not depend on the lock and stays.
     *
     * $encounter is stored in the session as given (legacy pages pass a string); a number
     * that is no encounter (0, or the date setEncounter() falls back to) is not checked.
     *
     * @throws EncounterNotForPatient the encounter is another patient's
     * @throws PatientChangedDuringRequest the session's patient is no longer $pid
     */
    public function setMainEncounter(int $pid, string $encounter): void
    {
        $number = is_numeric($encounter) ? (int) $encounter : 0;
        if ($pid > 0 && $number > 0) {
            $owner = ($this->encounterPatient)($number);
            if ($owner !== null && $owner !== $pid) {
                throw new EncounterNotForPatient();
            }
        }
        SessionUtil::updateSession(function (SessionInterface $session) use ($pid, $encounter, $number): array {
            $sessionPid = $session->get('pid');
            if ((is_numeric($sessionPid) ? (int) $sessionPid : 0) !== $pid) {
                throw new PatientChangedDuringRequest();
            }
            $values = ['encounter' => $encounter];
            $set = $this->current($session);
            if ($pid > 0 && $set->active()?->pid === $pid) {
                $values[self::SESSION_KEY] = $set->followMainEncounter($number)->toSession();
            }
            return [$values, []];
        });
    }

    /**
     * @param \Closure(PatientTabSet): PatientTabSet $change
     * @param bool $setMain copy the active tab's pid and encounter into the session, and close
     *        an open therapy group chart
     * @param ?string $closing the tab being closed: the session's patient changes only when
     *        it is the active one
     */
    private function change(\Closure $change, bool $setMain, ?string $closing = null): PatientTabSet
    {
        $result = PatientTabSet::empty();
        SessionUtil::updateSession(function (SessionInterface $session) use ($change, $setMain, $closing, &$result): array {
            $before = $this->current($session);
            $result = $change($before);
            $set = [self::SESSION_KEY => $result->toSession()];
            if (!$setMain || ($closing !== null && $before->activeId !== $closing)) {
                return [$set, []];
            }
            $active = $result->active();
            $set['pid'] = $active->pid ?? 0;
            $set['encounter'] = $active->encounter ?? 0;
            // A patient chart replaces a therapy group chart, as PatientSessionUtil::setPid() does.
            return [$set, ['therapy_group']];
        });
        return $result;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
