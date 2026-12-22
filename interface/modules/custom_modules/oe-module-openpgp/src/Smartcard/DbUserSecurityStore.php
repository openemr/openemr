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

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbUserSecurityStore implements UserSecurityStoreInterface
{
    public function get(int $userId): UserSecurityPreferences
    {
        SmartcardSchema::ensure();
        $row = QueryUtils::querySingleRow(
            'SELECT `user_id`, `card_login_enabled`, `webauthn_enabled`, `card_lock_enabled`,
                    `password_only`, `last_heartbeat`, `two_hop_verified`, `wot_revoked`
             FROM `openpgp_user_security`
             WHERE `user_id` = ?
             LIMIT 1',
            [$userId],
        );
        if (!is_array($row) || $row === []) {
            return new UserSecurityPreferences($userId);
        }
        /** @var array<string, mixed> $row */
        $hb = $row['last_heartbeat'] ?? null;
        return new UserSecurityPreferences(
            $userId,
            $this->flag($row['card_login_enabled'] ?? 0),
            $this->flag($row['webauthn_enabled'] ?? 0),
            $this->flag($row['card_lock_enabled'] ?? 0),
            $this->flag($row['password_only'] ?? 0),
            is_string($hb) && $hb !== '' ? new DateTimeImmutable($hb) : null,
            $this->flag($row['two_hop_verified'] ?? 0),
            $this->flag($row['wot_revoked'] ?? 0),
        );
    }

    public function save(UserSecurityPreferences $prefs): void
    {
        SmartcardSchema::ensure();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `openpgp_user_security`
                (`user_id`, `card_login_enabled`, `webauthn_enabled`, `card_lock_enabled`,
                 `password_only`, `last_heartbeat`, `two_hop_verified`, `wot_revoked`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                `card_login_enabled` = VALUES(`card_login_enabled`),
                `webauthn_enabled` = VALUES(`webauthn_enabled`),
                `card_lock_enabled` = VALUES(`card_lock_enabled`),
                `password_only` = VALUES(`password_only`),
                `last_heartbeat` = VALUES(`last_heartbeat`),
                `two_hop_verified` = VALUES(`two_hop_verified`),
                `wot_revoked` = VALUES(`wot_revoked`)',
            [
                $prefs->userId,
                $prefs->cardLoginEnabled ? 1 : 0,
                $prefs->webauthnEnabled ? 1 : 0,
                $prefs->cardLockEnabled ? 1 : 0,
                $prefs->passwordOnly ? 1 : 0,
                $prefs->lastHeartbeat?->format('Y-m-d H:i:s'),
                $prefs->twoHopVerified ? 1 : 0,
                $prefs->wotRevoked ? 1 : 0,
            ],
        );
    }

    public function revokeWot(int $userId, int $byUserId, DateTimeImmutable $at): void
    {
        SmartcardSchema::ensure();
        $current = $this->get($userId);
        $this->save(new UserSecurityPreferences(
            $userId,
            $current->cardLoginEnabled,
            $current->webauthnEnabled,
            $current->cardLockEnabled,
            $current->passwordOnly,
            $current->lastHeartbeat,
            $current->twoHopVerified,
            true,
        ));
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openpgp_user_security`
             SET `wot_revoked` = 1, `wot_revoked_at` = ?, `wot_revoked_by` = ?
             WHERE `user_id` = ?',
            [$at->format('Y-m-d H:i:s'), $byUserId, $userId],
        );
    }

    private function flag(mixed $value): bool
    {
        return $value === 1 || $value === '1' || $value === true;
    }
}
