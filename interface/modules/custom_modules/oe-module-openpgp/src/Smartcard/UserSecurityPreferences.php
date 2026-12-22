<?php

/**
 * Per-user smart card and Web of Trust flags. All features default off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use DateTimeImmutable;

final readonly class UserSecurityPreferences
{
    public function __construct(
        public int $userId,
        public bool $cardLoginEnabled = false,
        public bool $webauthnEnabled = false,
        public bool $cardLockEnabled = false,
        public bool $passwordOnly = false,
        public ?DateTimeImmutable $lastHeartbeat = null,
        public bool $twoHopVerified = false,
        public bool $wotRevoked = false,
    ) {
    }

    public function requiresPostLoginStep(bool $cardLoginGlobal, bool $webauthnGlobal): bool
    {
        if ($this->passwordOnly) {
            return false;
        }
        return ($cardLoginGlobal && $this->cardLoginEnabled)
            || ($webauthnGlobal && $this->webauthnEnabled);
    }

    public function lockApplies(bool $cardLockGlobal): bool
    {
        return $cardLockGlobal && $this->cardLockEnabled && !$this->passwordOnly;
    }

    public function withPasswordOnly(bool $passwordOnly): self
    {
        return new self(
            $this->userId,
            $this->cardLoginEnabled,
            $this->webauthnEnabled,
            $this->cardLockEnabled,
            $passwordOnly,
            $this->lastHeartbeat,
            $this->twoHopVerified,
            $this->wotRevoked,
        );
    }

    public function withHeartbeat(?DateTimeImmutable $at): self
    {
        return new self(
            $this->userId,
            $this->cardLoginEnabled,
            $this->webauthnEnabled,
            $this->cardLockEnabled,
            $this->passwordOnly,
            $at,
            $this->twoHopVerified,
            $this->wotRevoked,
        );
    }
}
