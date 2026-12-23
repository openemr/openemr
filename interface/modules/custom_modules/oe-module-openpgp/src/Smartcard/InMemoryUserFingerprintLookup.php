<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

final class InMemoryUserFingerprintLookup implements UserFingerprintLookupInterface
{
    /** @var array<int, list<string>> */
    private array $map = [];

    public function add(int $userId, string $fingerprint): void
    {
        $this->map[$userId][] = strtoupper($fingerprint);
    }

    public function fingerprintsForUser(int $userId): array
    {
        return $this->map[$userId] ?? [];
    }
}
