<?php

/**
 * Answers the upgrade sign-in's checks from the site's database, using the
 * same password, ACL and authentication code checks as the login page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Database\QueryUtils;

final class DatabaseSignInChecks implements SignInChecks
{
    /**
     * What AuthUtils::confirmPassword() reads in its API mode. All of it
     * exists from 7.0.2.
     */
    private const PASSWORD_COLUMNS = [
        'users_secure' => [
            'id', 'username', 'password', 'last_update_password', 'login_fail_counter',
            'last_login_fail', 'total_login_fail_counter', 'auto_block_emailed',
        ],
        'ip_tracking' => [
            'ip_string', 'total_ip_login_fail_counter', 'ip_login_fail_counter', 'ip_last_login_fail',
            'ip_auto_block_emailed', 'ip_force_block', 'ip_no_prevent_timing_attack',
        ],
    ];

    /**
     * What MfaUtils and its lockout counters read for a TOTP code. All of it
     * exists from 8.5.0.
     */
    private const TOTP_COLUMNS = [
        'login_mfa_registrations' => ['user_id', 'name', 'method', 'var1', 'last_used_step', 'last_challenge'],
        'users_secure' => ['last_challenge_response', 'mfa_fail_counter', 'mfa_last_fail'],
        'ip_tracking' => ['mfa_login_fail_counter', 'mfa_last_login_fail'],
    ];

    public function passwordSchemaPresent(): bool
    {
        return $this->hasColumns(self::PASSWORD_COLUMNS);
    }

    public function totpSchemaPresent(): bool
    {
        return $this->hasColumns(self::TOTP_COLUMNS);
    }

    public function verifyPassword(string $username, #[\SensitiveParameter] string $password): ?int
    {
        // The API mode counts failures toward the lockouts without starting
        // an application session.
        $authUtils = new AuthUtils('api');
        if (!$authUtils->confirmPassword($username, $password)) {
            return null;
        }
        $userId = $authUtils->getUserId();
        return is_int($userId) || (is_string($userId) && ctype_digit($userId)) ? (int) $userId : null;
    }

    public function isAdministrator(string $username): bool
    {
        return AclMain::aclCheckCore('admin', 'super', $username);
    }

    public function secondFactors(int $userId): SecondFactors
    {
        $methods = QueryUtils::fetchTableColumn(
            'SELECT DISTINCT `method` FROM `login_mfa_registrations` WHERE `user_id` = ?',
            'method',
            [$userId],
        );
        return new SecondFactors(
            totp: in_array(MfaUtils::TOTP, $methods, true),
            u2fKey: in_array(MfaUtils::U2F, $methods, true),
        );
    }

    public function verifyTotp(int $userId, string $code): bool
    {
        return (new MfaUtils($userId))->check($code, MfaUtils::TOTP) === true;
    }

    public function totpAccepted(int $userId, string $username): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users_secure` SET `last_challenge_response` = NOW() WHERE `id` = ?',
            [$userId],
            noLog: true,
        );
        AuthUtils::resetMfaChallengeCounters($username, collectIpAddresses()['ip']);
    }

    /**
     * @param array<string, list<string>> $required column names by table
     */
    private function hasColumns(array $required): bool
    {
        $rows = QueryUtils::fetchRecords(<<<'SQL'
            SELECT
                LOWER(`table_name`) AS `tbl`,
                LOWER(`column_name`) AS `col`
            FROM `information_schema`.`columns`
            WHERE
                `table_schema` = DATABASE()
                AND `table_name` IN (
                    'users_secure', 'ip_tracking', 'login_mfa_registrations'
                )
            SQL);
        $present = [];
        foreach ($rows as $row) {
            if (is_string($row['tbl'] ?? null) && is_string($row['col'] ?? null)) {
                $present[$row['tbl'] . '.' . $row['col']] = true;
            }
        }
        foreach ($required as $table => $columns) {
            foreach ($columns as $column) {
                if (!isset($present[$table . '.' . $column])) {
                    return false;
                }
            }
        }
        return true;
    }
}
