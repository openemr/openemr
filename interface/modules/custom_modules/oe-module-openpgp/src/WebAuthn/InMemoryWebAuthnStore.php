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

final class InMemoryWebAuthnStore implements WebAuthnStoreInterface
{
    /** @var array<string, WebAuthnCredential> */
    private array $rows = [];

    public function save(WebAuthnCredential $credential): void
    {
        $this->rows[$credential->credentialId] = $credential;
    }

    public function findByCredentialId(string $credentialId): ?WebAuthnCredential
    {
        return $this->rows[$credentialId] ?? null;
    }

    public function forUser(int $userId): array
    {
        $out = [];
        foreach ($this->rows as $cred) {
            if ($cred->userId === $userId && !$cred->revoked) {
                $out[] = $cred;
            }
        }
        return $out;
    }
}
