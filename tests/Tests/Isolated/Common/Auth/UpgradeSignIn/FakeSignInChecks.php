<?php

/**
 * A SignInChecks whose users and schema the test sets.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\UpgradeSignIn;

use OpenEMR\Common\Auth\UpgradeSignIn\SecondFactors;
use OpenEMR\Common\Auth\UpgradeSignIn\SignInChecks;

final class FakeSignInChecks implements SignInChecks
{
    public bool $passwordSchema = true;

    public bool $totpSchema = true;

    /** @var list<string> */
    public array $passwordsChecked = [];

    /** @var list<string> */
    public array $codesChecked = [];

    /** @var list<string> */
    public array $codesAccepted = [];

    /** @var array<string, array{id: int, password: string, administrator: bool, totpCode: ?string, u2fKey: bool}> */
    private array $users = [];

    public function addUser(string $username, string $password, bool $administrator, ?string $totpCode = null, bool $u2fKey = false): void
    {
        $this->users[$username] = [
            'id' => count($this->users) + 1,
            'password' => $password,
            'administrator' => $administrator,
            'totpCode' => $totpCode,
            'u2fKey' => $u2fKey,
        ];
    }

    public function passwordSchemaPresent(): bool
    {
        return $this->passwordSchema;
    }

    public function totpSchemaPresent(): bool
    {
        return $this->totpSchema;
    }

    public function verifyPassword(string $username, string $password): ?int
    {
        $this->passwordsChecked[] = $username;
        $user = $this->users[$username] ?? null;
        return $user !== null && $user['password'] === $password ? $user['id'] : null;
    }

    public function isAdministrator(string $username): bool
    {
        return $this->users[$username]['administrator'] ?? false;
    }

    public function secondFactors(int $userId): SecondFactors
    {
        $user = $this->userById($userId);
        return new SecondFactors(totp: $user['totpCode'] !== null, u2fKey: $user['u2fKey']);
    }

    public function verifyTotp(int $userId, string $code): bool
    {
        $this->codesChecked[] = $code;
        return $this->userById($userId)['totpCode'] === $code;
    }

    public function totpAccepted(int $userId, string $username): void
    {
        $this->codesAccepted[] = $username;
    }

    /**
     * @return array{id: int, password: string, administrator: bool, totpCode: ?string, u2fKey: bool}
     */
    private function userById(int $userId): array
    {
        foreach ($this->users as $user) {
            if ($user['id'] === $userId) {
                return $user;
            }
        }
        throw new \OutOfBoundsException('No user ' . $userId);
    }
}
