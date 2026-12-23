<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

use DateTimeImmutable;

final readonly class PublicKeyRecord
{
    public function __construct(
        public string $fingerprint,
        public string $armoredPublicKey,
        public ?DateTimeImmutable $revokedAt = null,
        public ?DateTimeImmutable $expiresAt = null,
    ) {
    }

    public function isRevoked(?DateTimeImmutable $now = null): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }
        $now ??= new DateTimeImmutable('now');
        return $this->expiresAt <= $now;
    }
}
