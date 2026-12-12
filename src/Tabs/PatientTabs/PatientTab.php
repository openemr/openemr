<?php

/**
 * One patient open in the tabbed UI: which patient, the encounter last chosen
 * for them, and when the tab was last used.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

final readonly class PatientTab
{
    public function __construct(
        public string $id,
        public int $pid,
        public int $encounter,
        public int $lastUsed,
    ) {
    }

    public function withEncounter(int $encounter): self
    {
        return new self($this->id, $this->pid, $encounter, $this->lastUsed);
    }

    public function withPid(int $pid): self
    {
        // A different patient starts with no encounter chosen.
        return new self($this->id, $pid, $pid === $this->pid ? $this->encounter : 0, $this->lastUsed);
    }

    public function usedAt(int $now): self
    {
        return new self($this->id, $this->pid, $this->encounter, $now);
    }

    /**
     * @return array{id: string, pid: int, encounter: int, lastUsed: int}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'pid' => $this->pid, 'encounter' => $this->encounter, 'lastUsed' => $this->lastUsed];
    }

    /**
     * The tab stored in the session, or null when the entry is not a tab.
     */
    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw)) {
            return null;
        }
        $id = $raw['id'] ?? null;
        $pid = $raw['pid'] ?? null;
        $encounter = $raw['encounter'] ?? 0;
        $lastUsed = $raw['lastUsed'] ?? 0;
        if (!is_string($id) || $id === '' || !is_int($pid) || $pid <= 0 || !is_int($encounter) || !is_int($lastUsed)) {
            return null;
        }
        return new self($id, $pid, $encounter, $lastUsed);
    }
}
