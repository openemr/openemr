<?php

/**
 * Lightweight, request-cached encounter sensitivity lookup without global UUID backfills.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final class DirectEncounterSensitivityLookup implements EncounterSensitivityLookupInterface
{
    /** @var array<string, ?string> */
    private array $patientCache = [];

    /** @var array<string, ?string> */
    private array $groupCache = [];

    /** @var Closure(string, list<int>): (array<string, mixed>|false) */
    private readonly Closure $queryRow;

    /**
     * @param (Closure(string, list<int>): (array<string, mixed>|false))|null $queryRow
     */
    public function __construct(?Closure $queryRow = null)
    {
        $this->queryRow = $queryRow ?? static function (string $sql, array $binds): array|false {
            $row = QueryUtils::querySingleRow($sql, $binds);
            if (!is_array($row)) {
                return false;
            }
            $result = [];
            foreach ($row as $key => $value) {
                $result[(string) $key] = $value;
            }

            return $result;
        };
    }

    public function getSensitivity(int $pid, int $encounter_id): ?string
    {
        $key = $pid . ':' . $encounter_id;
        if (array_key_exists($key, $this->patientCache)) {
            return $this->patientCache[$key];
        }

        $row = ($this->queryRow)(
            'SELECT sensitivity FROM form_encounter WHERE pid = ? AND encounter = ? LIMIT 1',
            [$pid, $encounter_id]
        );
        if (!is_array($row)) {
            return $this->patientCache[$key] = null;
        }
        $raw = $row['sensitivity'] ?? '';

        return $this->patientCache[$key] = is_string($raw) ? $raw : '';
    }

    public function getGroupSensitivity(int $groupId, int $encounter): ?string
    {
        $key = $groupId . ':' . $encounter;
        if (array_key_exists($key, $this->groupCache)) {
            return $this->groupCache[$key];
        }

        $row = ($this->queryRow)(
            'SELECT sensitivity FROM form_groups_encounter WHERE group_id = ? AND encounter = ? LIMIT 1',
            [$groupId, $encounter]
        );
        if (!is_array($row)) {
            return $this->groupCache[$key] = null;
        }
        $raw = $row['sensitivity'] ?? '';

        return $this->groupCache[$key] = is_string($raw) ? $raw : '';
    }
}
