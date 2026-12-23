<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

final readonly class WebAuthnCredential
{
    public function __construct(
        public int $userId,
        public string $credentialId,
        public string $publicKeyPem,
        public int $signCount,
        public bool $revoked = false,
    ) {
    }

    public function withSignCount(int $signCount): self
    {
        return new self($this->userId, $this->credentialId, $this->publicKeyPem, $signCount, $this->revoked);
    }
}
