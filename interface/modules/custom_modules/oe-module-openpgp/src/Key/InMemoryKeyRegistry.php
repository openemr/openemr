<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

final class InMemoryKeyRegistry implements KeyRegistryInterface
{
    /** @var array<string, PublicKeyRecord> */
    private array $byFingerprint = [];

    public function add(PublicKeyRecord $record): void
    {
        $this->byFingerprint[strtoupper($record->fingerprint)] = $record;
    }

    public function findByFingerprint(string $fingerprint): ?PublicKeyRecord
    {
        $needle = strtoupper($fingerprint);
        if (isset($this->byFingerprint[$needle])) {
            return $this->byFingerprint[$needle];
        }
        foreach ($this->byFingerprint as $fp => $record) {
            if (str_ends_with($fp, $needle) || str_ends_with($needle, $fp)) {
                return $record;
            }
        }
        return null;
    }

    public function all(): array
    {
        return array_values($this->byFingerprint);
    }
}
