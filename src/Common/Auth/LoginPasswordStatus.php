<?php

/**
 * What a signing-in user's stored password asks of them: whether it has
 * expired (the password_expiration_days global), and whether an administrator
 * has required a new one (users_secure.force_new_password).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use DateInterval;
use DateMalformedStringException;
use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final readonly class LoginPasswordStatus
{
    private function __construct(
        public bool $expired,
        public bool $mustChange,
    ) {
    }

    /** For a user whose password lives in a directory (LDAP), where neither applies. */
    public static function none(): self
    {
        return new self(false, false);
    }

    /**
     * @param ?int $userId the signed-in user, or null when neither check applies (no id, or an LDAP user)
     * @param int $expirationDays the password_expiration_days global; 0 or less turns expiry off
     */
    public static function forUser(?int $userId, int $expirationDays, DateTimeImmutable $now, LoggerInterface $logger): self
    {
        if ($userId === null) {
            return self::none();
        }
        $row = QueryUtils::querySingleRow(
            'SELECT `last_update_password`, `force_new_password` FROM `users_secure` WHERE `id` = ?',
            [$userId],
            log: false
        );
        return self::fromRow(is_array($row) ? $row : [], $expirationDays, $now, $logger);
    }

    /**
     * @param array<mixed> $row a users_secure row, or [] when the user has none
     */
    public static function fromRow(array $row, int $expirationDays, DateTimeImmutable $now, LoggerInterface $logger): self
    {
        $mustChange = ForcedPasswordChange::isSet($row['force_new_password'] ?? null);
        if ($expirationDays <= 0) {
            return new self(false, $mustChange);
        }

        $lastUpdate = $row['last_update_password'] ?? null;
        if (!is_string($lastUpdate) || $lastUpdate === '') {
            // A missing date counts as a change today, so the password is not expired.
            $logger->error('users_secure.last_update_password is missing; treating the password as not expired');
            return new self(false, $mustChange);
        }
        try {
            $changedOn = new DateTimeImmutable($lastUpdate);
        } catch (DateMalformedStringException $e) {
            $logger->error('users_secure.last_update_password is not a date; treating the password as not expired', ['exception' => $e]);
            return new self(false, $mustChange);
        }

        // Compare calendar days: the password expires at the start of the day
        // $expirationDays after it was last changed.
        $expiresOn = $changedOn->setTime(0, 0)->add(new DateInterval('P' . $expirationDays . 'D'));
        return new self($now->setTime(0, 0) >= $expiresOn, $mustChange);
    }
}
