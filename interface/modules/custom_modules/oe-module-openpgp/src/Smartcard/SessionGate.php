<?php

/**
 * Post-login card step and heartbeat lock decisions. Pure logic for tests.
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

final readonly class SessionGate
{
    public const SESSION_PASSED = 'openpgp_card_passed';
    public const SESSION_PASSED_USER = 'openpgp_card_passed_user';

    /** @var list<string> */
    private const ALLOWED_WHILE_PENDING = [
        'card-login.php',
        'card-verify.php',
        'webauthn.php',
        'card-register.php',
        'card-heartbeat.php',
        'card-lock.php',
        'user-security.php',
        'logout.php',
        'login.php',
    ];

    public function __construct(
        private OpenPgpModuleSettings $settings,
    ) {
    }

    public function shouldRedirectToCardStep(
        bool $loggedIn,
        UserSecurityPreferences $prefs,
        bool $cardStepPassed,
        string $scriptName,
    ): bool {
        if (!$loggedIn) {
            return false;
        }
        if (!$prefs->requiresPostLoginStep(
            $this->settings->isCardLoginEnabled(),
            $this->settings->isWebAuthnEnabled(),
        )) {
            return false;
        }
        if ($cardStepPassed) {
            return false;
        }
        return !$this->isAllowedWhilePending($scriptName);
    }

    public function shouldEndSessionForLock(
        bool $loggedIn,
        UserSecurityPreferences $prefs,
        DateTimeImmutable $now,
    ): bool {
        if (!$loggedIn || !$prefs->lockApplies($this->settings->isCardLockEnabled())) {
            return false;
        }
        if ($prefs->lastHeartbeat === null) {
            return true;
        }
        $age = $now->getTimestamp() - $prefs->lastHeartbeat->getTimestamp();
        return $age > $this->settings->getCardLockHeartbeatSeconds();
    }

    public function isAllowedWhilePending(string $scriptName): bool
    {
        $base = basename($scriptName);
        return in_array($base, self::ALLOWED_WHILE_PENDING, true);
    }
}
