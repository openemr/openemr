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

interface ChallengeStoreInterface
{
    public function save(LoginChallenge $challenge): void;

    public function find(string $id): ?LoginChallenge;

    public function markUsed(string $id, DateTimeImmutable $usedAt): void;
}
