<?php

/**
 * Records companion heartbeats and card-removal lock events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use DateTimeImmutable;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final class CardLockService
{
    public function __construct(
        private readonly OpenPgpModuleSettings $settings,
        private readonly UserSecurityStoreInterface $users,
        private readonly SessionGate $gate,
    ) {
    }

    public function heartbeat(int $userId, DateTimeImmutable $now, bool $cardPresent): bool
    {
        $prefs = $this->users->get($userId);
        if (!$prefs->lockApplies($this->settings->isCardLockEnabled())) {
            return true;
        }
        if (!$cardPresent) {
            $this->users->save($prefs->withHeartbeat(null));
            return false;
        }
        $this->users->save($prefs->withHeartbeat($now));
        return true;
    }

    public function sessionMustEnd(int $userId, DateTimeImmutable $now): bool
    {
        $prefs = $this->users->get($userId);
        return $this->gate->shouldEndSessionForLock(true, $prefs, $now);
    }
}
