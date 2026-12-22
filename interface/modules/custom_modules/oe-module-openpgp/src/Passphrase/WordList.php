<?php

/**
 * Diceware-style word list. Passphrases are always four words; a language is
 * only usable when the list has enough words for >= 50 bits of entropy.
 *
 * log2(5793^4) ≈ 50.01 bits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Passphrase;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final readonly class WordList
{
    /** Minimum list size for four-word passphrases (>= 50 bits). */
    public const MIN_WORDS_FOR_ENTROPY = 5793;

    /** Passphrase format is fixed at four hyphen-joined words. */
    public const WORDS_PER_PASSPHRASE = 4;

    /**
     * @param non-empty-list<string> $words
     */
    private function __construct(private array $words)
    {
    }

    public static function fromFile(string $path): self
    {
        if (!is_readable($path)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: word list missing');
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || $lines === []) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: word list empty');
        }
        $words = [];
        $seen = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $word = PassphraseEncoding::nfc(mb_strtolower($line, 'UTF-8'));
            if (isset($seen[$word])) {
                continue;
            }
            $seen[$word] = true;
            $words[] = $word;
        }
        if ($words === []) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: word list empty');
        }
        return new self($words);
    }

    /**
     * @return non-empty-list<string>
     */
    public function words(): array
    {
        return $this->words;
    }

    public function count(): int
    {
        return count($this->words);
    }

    /**
     * Whether this list may be offered for passphrase generation.
     */
    public function isUsable(): bool
    {
        return $this->count() >= self::MIN_WORDS_FOR_ENTROPY;
    }

    /**
     * Always four words when usable; refuses undersized lists.
     *
     * @throws OpenPgpCryptoException
     */
    public function wordCountForPassphrase(): int
    {
        if (!$this->isUsable()) {
            throw new OpenPgpCryptoException(
                'OpenPGP operation failed: word list below entropy threshold'
            );
        }
        return self::WORDS_PER_PASSPHRASE;
    }

    public function contains(string $word): bool
    {
        return in_array(PassphraseEncoding::nfc(mb_strtolower($word, 'UTF-8')), $this->words, true);
    }
}
