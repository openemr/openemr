<?php

/**
 * Typed accessors for OpenPGP module globals (all default off / server).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Settings;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
use OpenEMR\Services\Globals\GlobalSetting;

final readonly class OpenPgpModuleSettings
{
    public const SECTION = 'OpenPGP';

    public const SIGN_DOCUMENTS = 'openpgp_sign_documents';
    public const ESIGN_ENABLED = 'openpgp_esign_enabled';
    public const SHOW_VERIFICATION = 'openpgp_show_verification';
    public const TRANSFER_ENABLED = 'openpgp_transfer_enabled';
    public const EMAIL_ENCRYPT = 'openpgp_email_encrypt';
    public const BLOCK_PLAIN_EMAIL = 'openpgp_block_plain_email';
    public const PASSWORD_FALLBACK = 'openpgp_password_fallback';
    public const UNSIGNED_IS_FAILURE = 'openpgp_unsigned_is_failure';
    public const KEY_MODE = 'openpgp_key_mode';
    /** Prefer Argon2/AEAD symmetric packages for GnuPG >= 2.4 recipients (off = interoperable default). */
    public const SYMMETRIC_AEAD_GNUPG24 = 'openpgp_symmetric_aead_gnupg24';
    public const PASSPHRASE_LANGUAGE = 'openpgp_passphrase_language';

    public function __construct(
        private OEGlobalsBag $globals,
    ) {
    }

    public static function fromGlobals(): self
    {
        return new self(OEGlobalsBag::getInstance());
    }

    /**
     * @return array<string, array{title: string, description: string, type: string, default: string}>
     */
    public static function globalSettingDefinitions(): array
    {
        return [
            self::SIGN_DOCUMENTS => [
                'title' => 'Sign new documents with the site OpenPGP key',
                'description' => 'When on, newly stored documents are signed with the site key (fail-open if signing fails).',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::ESIGN_ENABLED => [
                'title' => 'Offer OpenPGP signature in e-sign dialog',
                'description' => 'Shows an optional "Also sign with my OpenPGP key" checkbox when the clinician has a registered key.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::SHOW_VERIFICATION => [
                'title' => 'Show signature verification status',
                'description' => 'Display signature status and a Verify signature action on documents and e-signs.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::TRANSFER_ENABLED => [
                'title' => 'Enable secure OpenPGP transfer (USB / email)',
                'description' => 'Adds Send securely export/import using encrypted OpenPGP packages.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::EMAIL_ENCRYPT => [
                'title' => 'Encrypt document email attachments',
                'description' => 'When the recipient has a verified key, encrypt the ordinary Send document by email attachment.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::BLOCK_PLAIN_EMAIL => [
                'title' => 'Block unencrypted document email',
                'description' => 'Refuse plaintext document email. Requires Encrypt document email attachments to be on.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::PASSWORD_FALLBACK => [
                'title' => 'Allow password-protected packages',
                'description' => 'Permit symmetrically encrypted packages for recipients without a verified key. Requires at least one passphrase language with status "reviewed" and enough words; otherwise the fallback stays unavailable.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::UNSIGNED_IS_FAILURE => [
                'title' => 'Treat unsigned documents as verification failure',
                'description' => 'When off (default), unsigned documents show as not signed (neutral). When on, they count as failed verification.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::KEY_MODE => [
                'title' => 'OpenPGP key mode',
                'description' => 'server | browser | hybrid. Only applies when a signing feature above is enabled. Default: server.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'server',
            ],
            self::SYMMETRIC_AEAD_GNUPG24 => [
                'title' => 'Recipient uses GnuPG >= 2.4 (Argon2/AEAD packages)',
                'description' => 'When off (default), password packages use AES-256 with max iterated-salted S2K for wide interoperability. When on, packages may use Argon2/AEAD (GnuPG 2.4+ recipients).',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::PASSPHRASE_LANGUAGE => [
                'title' => 'Passphrase word list language',
                'description' => 'Diceware passphrase language (independent of UI language). Only languages with status "reviewed" and >= 5793 words are offered (e.g. en-US).',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'en-US',
            ],
        ];
    }

    /**
     * Build settings from an explicit map (tests / non-request contexts).
     *
     * Every known OpenPGP key is seeded with its declared default so
     * {@see OEGlobalsBag::get()} does not fall through to a polluted
     * `$GLOBALS` for missing keys (all feature toggles stay off by default).
     *
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        $defaults = [];
        foreach (self::globalSettingDefinitions() as $key => $definition) {
            $defaults[$key] = $definition['default'];
        }
        $bag = new OEGlobalsBag(array_merge($defaults, $values));
        return new self($bag);
    }

    public function isSignDocumentsEnabled(): bool
    {
        return $this->globals->getBoolean(self::SIGN_DOCUMENTS);
    }

    public function isEsignEnabled(): bool
    {
        return $this->globals->getBoolean(self::ESIGN_ENABLED);
    }

    public function isShowVerificationEnabled(): bool
    {
        return $this->globals->getBoolean(self::SHOW_VERIFICATION);
    }

    public function isTransferEnabled(): bool
    {
        return $this->globals->getBoolean(self::TRANSFER_ENABLED);
    }

    public function isEmailEncryptEnabled(): bool
    {
        return $this->globals->getBoolean(self::EMAIL_ENCRYPT);
    }

    public function isBlockPlainEmailEnabled(): bool
    {
        return $this->globals->getBoolean(self::BLOCK_PLAIN_EMAIL)
            && $this->isEmailEncryptEnabled();
    }

    /**
     * openpgp_block_plain_email may only take effect while email encrypt is on.
     */
    public function canEnableBlockPlainEmail(): bool
    {
        return $this->isEmailEncryptEnabled();
    }

    /**
     * Feature toggles that require a crypto backend are treated as off when
     * none is available (settings UI should also refuse to turn them on).
     */
    public function featuresAllowed(bool $cryptoBackendAvailable): bool
    {
        return $cryptoBackendAvailable;
    }

    public function isSignDocumentsEffectivelyEnabled(bool $cryptoBackendAvailable): bool
    {
        return $cryptoBackendAvailable && $this->isSignDocumentsEnabled();
    }

    public function isPasswordFallbackEnabled(): bool
    {
        return $this->globals->getBoolean(self::PASSWORD_FALLBACK);
    }

    /**
     * Password fallback is usable only when the setting is on and at least one
     * reviewed passphrase language meets the entropy gate. Candidate lists are
     * never offered.
     */
    public function isPasswordFallbackEffectivelyEnabled(PassphraseLanguageCatalog $catalog): bool
    {
        return $this->isPasswordFallbackEnabled() && $catalog->available() !== [];
    }

    public function isUnsignedFailure(): bool
    {
        return $this->globals->getBoolean(self::UNSIGNED_IS_FAILURE);
    }

    public function getKeyMode(): string
    {
        $mode = $this->globals->getString(self::KEY_MODE);
        return match ($mode) {
            'browser', 'hybrid', 'server' => $mode,
            default => 'server',
        };
    }

    /**
     * When true, symmetric packages may use Argon2/AEAD (for GnuPG >= 2.4
     * recipients). Default false = interoperable AES-256 iterated-salted S2K.
     */
    public function preferSymmetricAeadForGnuPg24Recipients(): bool
    {
        return $this->globals->getBoolean(self::SYMMETRIC_AEAD_GNUPG24);
    }

    /**
     * Requested passphrase language code (e.g. en-US, nb, ru). Availability is
     * enforced separately via PassphraseLanguageCatalog (reviewed + entropy).
     */
    public function getPassphraseLanguageCode(): string
    {
        $code = $this->globals->getString(self::PASSPHRASE_LANGUAGE);
        if ($code === '' || $code === 'en') {
            return 'en-US';
        }
        return $code;
    }
}
