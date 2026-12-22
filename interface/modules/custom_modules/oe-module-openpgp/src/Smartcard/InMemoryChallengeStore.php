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

final class InMemoryChallengeStore implements ChallengeStoreInterface
{
    /** @var array<string, LoginChallenge> */
    private array $rows = [];

    public function save(LoginChallenge $challenge): void
    {
        $this->rows[$challenge->id] = $challenge;
    }

    public function find(string $id): ?LoginChallenge
    {
        return $this->rows[$id] ?? null;
    }

    public function markUsed(string $id, DateTimeImmutable $usedAt): void
    {
        $existing = $this->rows[$id] ?? null;
        if ($existing === null) {
            return;
        }
        $this->rows[$id] = new LoginChallenge(
            $existing->id,
            $existing->userId,
            $existing->purpose,
            $existing->payload,
            $existing->created,
            $existing->expiresAt,
            $usedAt,
        );
    }
}
