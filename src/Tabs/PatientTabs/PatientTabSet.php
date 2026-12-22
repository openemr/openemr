<?php

/**
 * The patients a user has open in the tabbed UI, and which one is active.
 *
 * Only the active tab's patient and encounter are the session's main pid and
 * encounter, which is what the rest of OpenEMR reads. The others are kept so
 * switching back restores them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

final readonly class PatientTabSet
{
    /**
     * @param list<PatientTab> $tabs
     */
    private function __construct(
        public array $tabs,
        public ?string $activeId,
    ) {
    }

    public static function empty(): self
    {
        return new self([], null);
    }

    /**
     * The set stored in the session. Anything unreadable is dropped, and an
     * active ID that names no tab is cleared.
     */
    public static function fromSession(mixed $raw): self
    {
        if (!is_array($raw)) {
            return self::empty();
        }
        $tabs = [];
        $seenPids = [];
        $rawTabs = $raw['tabs'] ?? [];
        foreach (is_array($rawTabs) ? $rawTabs : [] as $rawTab) {
            $tab = PatientTab::fromArray($rawTab);
            if ($tab === null || isset($seenPids[$tab->pid])) {
                continue;
            }
            $seenPids[$tab->pid] = true;
            $tabs[] = $tab;
        }
        $activeId = $raw['active'] ?? null;
        $set = new self($tabs, null);
        return is_string($activeId) && $set->find($activeId) !== null ? new self($tabs, $activeId) : $set;
    }

    /**
     * @return array{active: ?string, tabs: list<array{id: string, pid: int, encounter: int, lastUsed: int}>}
     */
    public function toSession(): array
    {
        return ['active' => $this->activeId, 'tabs' => array_map(static fn(PatientTab $tab): array => $tab->toArray(), $this->tabs)];
    }

    public function active(): ?PatientTab
    {
        return $this->activeId === null ? null : $this->find($this->activeId);
    }

    public function find(string $id): ?PatientTab
    {
        foreach ($this->tabs as $tab) {
            if ($tab->id === $id) {
                return $tab;
            }
        }
        return null;
    }

    public function findByPid(int $pid): ?PatientTab
    {
        foreach ($this->tabs as $tab) {
            if ($tab->pid === $pid) {
                return $tab;
            }
        }
        return null;
    }

    /**
     * Open $pid in a new active tab, or make its tab active when it is already open.
     *
     * @throws PatientTabLimitReached when $max patients are already open
     */
    public function open(int $pid, string $newId, int $now, int $max): self
    {
        $existing = $this->findByPid($pid);
        if ($existing !== null) {
            return $this->activate($existing->id, $now);
        }
        if (count($this->tabs) >= max(1, $max)) {
            throw new PatientTabLimitReached(max(1, $max));
        }
        return new self([...$this->tabs, new PatientTab($newId, $pid, 0, $now)], $newId);
    }

    /**
     * Open $pid as the only patient: one patient at a time, when Multiple Patient Tabs
     * (gbl_multi_patient_tabs) is off. The patient open before is closed, as opening a
     * patient replaced the one shown before patient tabs; its pages then name a tab that
     * is gone, so the guard refuses their requests. The same patient again keeps its tab.
     */
    public function openAlone(int $pid, string $newId, int $now): self
    {
        $existing = $this->findByPid($pid);
        if ($existing !== null) {
            return new self([$existing->usedAt($now)], $existing->id);
        }
        return new self([new PatientTab($newId, $pid, 0, $now)], $newId);
    }

    /**
     * @throws UnknownPatientTab
     */
    public function activate(string $id, int $now): self
    {
        if ($this->find($id) === null) {
            throw new UnknownPatientTab();
        }
        return $this->replacing($id, static fn(PatientTab $tab): PatientTab => $tab->usedAt($now), $id);
    }

    /**
     * Close a tab. Closing the active tab leaves no tab active: the user picks
     * the next patient, so OpenEMR never switches patient on its own.
     */
    public function close(string $id): self
    {
        $tabs = array_values(array_filter($this->tabs, static fn(PatientTab $tab): bool => $tab->id !== $id));
        return new self($tabs, $this->activeId === $id ? null : $this->activeId);
    }

    /**
     * Show no patient (the Calendar badge): every patient stays open, and none
     * is active until the user picks one again.
     */
    public function showNone(): self
    {
        return new self($this->tabs, null);
    }

    /**
     * Follow a change of the session's main pid asked for outside the tabs (a
     * page that sets the pid itself rather than through patient-tabs.js).
     *
     * An already-open patient becomes active. Otherwise the patient opens in a
     * new tab, as every other way of opening a patient does. When $max
     * patients are already open the change is refused: a tab is never
     * repointed to another patient, because the pages already open under it
     * would then act on the new patient.
     *
     * With $alone (Multiple Patient Tabs off), the patient replaces the one open
     * instead: see openAlone().
     *
     * @throws PatientTabLimitReached when $max patients are already open
     */
    public function followMainPid(int $pid, string $newId, int $now, int $max, bool $alone = false): self
    {
        if ($pid <= 0) {
            return $this->activeId === null ? $this : $this->close($this->activeId);
        }
        return $alone ? $this->openAlone($pid, $newId, $now) : $this->open($pid, $newId, $now, $max);
    }

    /**
     * Follow a change of the session's main encounter: the active tab keeps it.
     */
    public function followMainEncounter(int $encounter): self
    {
        if ($this->activeId === null) {
            return $this;
        }
        return $this->replacing($this->activeId, static fn(PatientTab $tab): PatientTab => $tab->withEncounter($encounter), $this->activeId);
    }

    /**
     * @param \Closure(PatientTab): PatientTab $change
     */
    private function replacing(string $id, \Closure $change, ?string $activeId): self
    {
        $tabs = array_map(static fn(PatientTab $tab): PatientTab => $tab->id === $id ? $change($tab) : $tab, $this->tabs);
        return new self($tabs, $activeId);
    }
}
