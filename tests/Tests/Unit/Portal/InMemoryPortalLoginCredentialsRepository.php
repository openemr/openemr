<?php

/**
 * In-memory PortalLoginCredentialsRepository for tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Portal;

use OpenEMR\Controllers\Portal\PortalLoginCredentialsRepository;

/**
 * In-memory PortalLoginCredentialsRepository for tests.
 */
/**
 * @phpstan-import-type PatientAccessOnsiteRow from PortalLoginCredentialsRepository
 * @phpstan-import-type PatientDataRow from PortalLoginCredentialsRepository
 * @phpstan-import-type ProviderInfoRow from PortalLoginCredentialsRepository
 */
final class InMemoryPortalLoginCredentialsRepository implements PortalLoginCredentialsRepository
{
    /** @var array<string, PatientAccessOnsiteRow> */
    public array $stubByOneTimeToken = [];
    /** @var array<string, PatientAccessOnsiteRow> */
    public array $stubByLoginUsername = [];
    /** @var array<string, PatientAccessOnsiteRow> */
    public array $stubByUsername = [];
    /** @var array<int, PatientDataRow> */
    public array $stubPatientData = [];
    /** @var array<int, ProviderInfoRow> */
    public array $stubProviderInfo = [];

    /** @var list<string> */
    public array $clearedOneTimeTokens = [];
    /** @var list<array{id: int, hash: string}> */
    public array $passwordHashUpdates = [];
    /** @var list<array{id: int, login: string, hash: string}> */
    public array $loginAndPasswordUpdates = [];

    public function fetchByOneTimeToken(string $token): ?array
    {
        return $this->stubByOneTimeToken[$token] ?? null;
    }

    public function fetchByLoginUsername(string $loginUsername): ?array
    {
        return $this->stubByLoginUsername[$loginUsername] ?? null;
    }

    public function fetchByUsername(string $username): ?array
    {
        return $this->stubByUsername[$username] ?? null;
    }

    public function clearOneTimeToken(string $token): void
    {
        $this->clearedOneTimeTokens[] = $token;
    }

    public function updatePasswordHash(int $id, string $newHash): void
    {
        $this->passwordHashUpdates[] = ['id' => $id, 'hash' => $newHash];
    }

    public function updateLoginAndPassword(int $id, string $loginUsername, string $newHash): void
    {
        $this->loginAndPasswordUpdates[] = ['id' => $id, 'login' => $loginUsername, 'hash' => $newHash];
    }

    public function fetchPatientData(int $pid): ?array
    {
        return $this->stubPatientData[$pid] ?? null;
    }

    public function fetchProviderInfo(int $providerId): ?array
    {
        return $this->stubProviderInfo[$providerId] ?? null;
    }
}
