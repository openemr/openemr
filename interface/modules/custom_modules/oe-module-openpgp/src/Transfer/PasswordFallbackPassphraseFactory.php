<?php

/**
 * Builds diceware passphrases for password-fallback packages.
 *
 * Refuses when the setting is off or no reviewed passphrase language exists.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseGenerator;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final readonly class PasswordFallbackPassphraseFactory
{
    public function __construct(
        private OpenPgpModuleSettings $settings,
        private PassphraseLanguageCatalog $catalog,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->settings->isPasswordFallbackEffectivelyEnabled($this->catalog);
    }

    /**
     * @throws OpenPgpCryptoException when fallback is unavailable
     */
    public function generate(): string
    {
        if (!$this->isAvailable()) {
            throw new OpenPgpCryptoException(
                'OpenPGP operation failed: password fallback unavailable'
            );
        }
        $lang = $this->catalog->resolve($this->settings->getPassphraseLanguageCode());
        $list = $this->catalog->load($lang);
        return (new PassphraseGenerator($list))->generate();
    }
}
