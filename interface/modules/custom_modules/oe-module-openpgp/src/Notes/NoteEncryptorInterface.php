<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Notes;

interface NoteEncryptorInterface
{
    /**
     * @param list<string> $recipientPublicKeysArmored
     */
    public function encryptTo(string $plaintext, array $recipientPublicKeysArmored): string;

    public function decryptWithSecret(string $ciphertext, string $armoredSecret, string $passphrase): string;
}
