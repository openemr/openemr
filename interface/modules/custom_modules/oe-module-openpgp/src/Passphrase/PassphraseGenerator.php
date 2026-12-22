<?php

/**
 * Diceware-style passphrase: N lowercase words joined by '-'.
 *
 * Uses random_int() only. Never logs or returns the passphrase via exceptions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Passphrase;

final readonly class PassphraseGenerator
{
    public function __construct(
        private WordList $wordList,
    ) {
    }

    public function generate(): string
    {
        $n = $this->wordList->wordCountForPassphrase();
        $words = $this->wordList->words();
        $max = count($words) - 1;
        $picked = [];
        for ($i = 0; $i < $n; $i++) {
            $picked[] = PassphraseEncoding::nfc($words[random_int(0, $max)]);
        }
        return PassphraseEncoding::nfc(implode('-', $picked));
    }

    public function wordCount(): int
    {
        return $this->wordList->wordCountForPassphrase();
    }
}
