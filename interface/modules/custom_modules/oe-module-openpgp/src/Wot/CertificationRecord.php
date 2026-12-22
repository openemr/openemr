<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

use DateTimeImmutable;

final readonly class CertificationRecord
{
    /**
     * @param array<string, string> $notations
     */
    public function __construct(
        public string $signerFingerprint,
        public string $signedFingerprint,
        public array $notations = [],
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $revokedAt = null,
    ) {
    }

    public function isValidAt(DateTimeImmutable $now): bool
    {
        if ($this->revokedAt !== null) {
            return false;
        }
        if ($this->expiresAt !== null && $this->expiresAt <= $now) {
            return false;
        }
        return true;
    }
}
