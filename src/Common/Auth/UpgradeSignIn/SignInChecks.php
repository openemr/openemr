<?php

/**
 * The account and schema lookups the upgrade sign-in makes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

interface SignInChecks
{
    /**
     * Whether the database has every table and column the password check
     * reads. Older databases fail that check with an SQL error.
     */
    public function passwordSchemaPresent(): bool;

    /**
     * Whether the database has every table and column the authentication
     * code check reads.
     */
    public function totpSchemaPresent(): bool;

    /**
     * Counts a failure toward the usual user and address lockouts.
     *
     * @return ?int the user's id, or null when the sign-in failed
     */
    public function verifyPassword(string $username, #[\SensitiveParameter] string $password): ?int;

    public function isAdministrator(string $username): bool;

    public function secondFactors(int $userId): SecondFactors;

    /**
     * Counts a failure toward the authentication code lockouts and refuses a
     * code that was already used.
     */
    public function verifyTotp(int $userId, string $code): bool;

    /**
     * Records a correct authentication code, as the login page does.
     */
    public function totpAccepted(int $userId, string $username): void;
}
