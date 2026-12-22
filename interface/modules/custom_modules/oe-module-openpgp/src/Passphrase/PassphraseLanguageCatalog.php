<?php

/**
 * Resolves which passphrase languages are shippable from wordlists/ on disk.
 *
 * A language appears in settings only when its .status file is "reviewed" and
 * the word list meets the entropy threshold. Passphrase language is independent
 * of the OpenEMR UI language.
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

final readonly class PassphraseLanguageCatalog
{
    public function __construct(
        private string $wordlistsDirectory,
    ) {
    }

    public static function fromModuleRoot(string $moduleRoot): self
    {
        return new self(rtrim($moduleRoot, '/') . '/wordlists');
    }

    /**
     * @return list<PassphraseLanguage>
     */
    public function available(): array
    {
        $out = [];
        foreach (PassphraseLanguage::cases() as $lang) {
            if ($this->isAvailable($lang)) {
                $out[] = $lang;
            }
        }
        return $out;
    }

    public function isAvailable(PassphraseLanguage $language): bool
    {
        if (!$this->isReviewed($language)) {
            return false;
        }
        $path = $this->pathFor($language);
        if (!is_readable($path)) {
            return false;
        }
        try {
            return WordList::fromFile($path)->isUsable();
        } catch (OpenPgpCryptoException) {
            return false;
        }
    }

    /**
     * First reviewed+usable language, preferring the requested code when valid.
     *
     * @throws OpenPgpCryptoException when no reviewed language is available
     */
    public function resolve(string $requestedCode): PassphraseLanguage
    {
        $available = $this->available();
        if ($available === []) {
            throw new OpenPgpCryptoException(
                'OpenPGP operation failed: no reviewed passphrase language available'
            );
        }
        foreach ($available as $lang) {
            if ($lang->value === $requestedCode) {
                return $lang;
            }
        }
        return $available[0];
    }

    public function isReviewed(PassphraseLanguage $language): bool
    {
        $path = $this->wordlistsDirectory . '/' . $language->statusFileName();
        if (!is_readable($path)) {
            return false;
        }
        $status = $this->readStatus($path);
        return $status === 'reviewed';
    }

    public function pathFor(PassphraseLanguage $language): string
    {
        return $this->wordlistsDirectory . '/' . $language->wordListFileName();
    }

    /**
     * @throws OpenPgpCryptoException
     */
    public function load(PassphraseLanguage $language): WordList
    {
        if (!$this->isReviewed($language)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: passphrase language not reviewed');
        }
        $list = WordList::fromFile($this->pathFor($language));
        $list->wordCountForPassphrase();
        return $list;
    }

    private function readStatus(string $path): string
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return '';
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'status:')) {
                return strtolower(trim(substr($line, strlen('status:'))));
            }
        }
        return '';
    }
}
