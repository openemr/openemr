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

interface WebAuthnStoreInterface
{
    public function save(WebAuthnCredential $credential): void;

    public function findByCredentialId(string $credentialId): ?WebAuthnCredential;

    /**
     * @return list<WebAuthnCredential>
     */
    public function forUser(int $userId): array;
}
