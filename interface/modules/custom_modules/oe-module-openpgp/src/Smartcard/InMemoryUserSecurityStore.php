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

final class InMemoryUserSecurityStore implements UserSecurityStoreInterface
{
    /** @var array<int, UserSecurityPreferences> */
    private array $rows = [];

    public function get(int $userId): UserSecurityPreferences
    {
        return $this->rows[$userId] ?? new UserSecurityPreferences($userId);
    }

    public function save(UserSecurityPreferences $prefs): void
    {
        $this->rows[$prefs->userId] = $prefs;
    }
}
