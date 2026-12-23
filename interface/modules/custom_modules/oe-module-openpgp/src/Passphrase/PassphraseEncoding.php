<?php

/**
 * Unicode NFC for passphrase word lists and user-typed passphrases.
 *
 * Lists and generated passphrases are stored/emitted as NFC. User input is
 * NFC-normalized before it is passed to gpg so an NFD-typed passphrase still
 * decrypts. External plain-gpg recipients must type NFC (see module README).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Passphrase;

use Normalizer;

final class PassphraseEncoding
{
    /**
     * Normalize to Unicode NFC. Falls back to the input if intl cannot form NFC.
     */
    public static function nfc(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        return is_string($normalized) ? $normalized : $value;
    }
}
