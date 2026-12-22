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
    public const CARD_LOGIN = 'openpgp_card_login';
    public const WEBAUTHN = 'openpgp_webauthn';
    public const CARD_LOCK = 'openpgp_card_lock';
    public const CARD_LOCK_HEARTBEAT = 'openpgp_card_lock_heartbeat';
    public const SENSITIVE_NOTES = 'openpgp_sensitive_notes';
    public const ESCROW_KEY = 'openpgp_escrow_key';
    public const AUDIT_CHAIN = 'openpgp_audit_chain';
    public const WOT_ENABLED = 'openpgp_wot_enabled';
    public const WOT_MAX_HOPS = 'openpgp_wot_max_hops';
    public const WEBAUTHN_RP_ID = 'openpgp_webauthn_rp_id';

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
            self::CARD_LOGIN => [
                'title' => 'Require OpenPGP card step after login',
                'description' => 'When on, users with the per-user card step enabled must sign a challenge after password (and MFA) login. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::WEBAUTHN => [
                'title' => 'Allow WebAuthn / FIDO2 as the post-login card step',
                'description' => 'When on, a registered FIDO2 key (for example Nitrokey 3) can satisfy the post-login step. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CARD_LOCK => [
                'title' => 'Lock session when the OpenPGP card is removed',
                'description' => 'When on, users with card lock enabled lose the session if the companion reports removal or the heartbeat is missing. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CARD_LOCK_HEARTBEAT => [
                'title' => 'Card lock heartbeat timeout (seconds)',
                'description' => 'Session ends if no card heartbeat arrives within this many seconds. Default 30. Used only when card lock is on.',
                'type' => GlobalSetting::DATA_TYPE_NUMBER,
                'default' => '30',
            ],
            self::SENSITIVE_NOTES => [
                'title' => 'Encrypted sensitive notes',
                'description' => 'Adds a per-patient Sensitive note page. Requires an institutional escrow key fingerprint. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::ESCROW_KEY => [
                'title' => 'Institutional escrow key fingerprint',
                'description' => 'Fingerprint of the escrow public key in the OpenPGP key registry. Sensitive notes cannot be enabled without it.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::AUDIT_CHAIN => [
                'title' => 'Hash-chain module audit entries',
                'description' => 'When on, module audit entries are hash-chained and signed periodically with the site key. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::WOT_ENABLED => [
                'title' => 'Web of Trust patient-access narrowing',
                'description' => 'When on, Web of Trust may narrow patient access. It never grants more than the user role allows. Off by default.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::WOT_MAX_HOPS => [
                'title' => 'Web of Trust maximum hops',
                'description' => 'Maximum certification hops from a trust anchor. Default 2.',
                'type' => GlobalSetting::DATA_TYPE_NUMBER,
                'default' => '2',
            ],
            self::WEBAUTHN_RP_ID => [
                'title' => 'WebAuthn relying party ID',
                'description' => 'RP ID for FIDO2 assertions, typically the site hostname. Empty uses the request host.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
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

    public function isCardLoginEnabled(): bool
    {
        return $this->globals->getBoolean(self::CARD_LOGIN);
    }

    public function isWebAuthnEnabled(): bool
    {
        return $this->globals->getBoolean(self::WEBAUTHN);
    }

    public function isCardLockEnabled(): bool
    {
        return $this->globals->getBoolean(self::CARD_LOCK);
    }

    public function getCardLockHeartbeatSeconds(): int
    {
        $seconds = $this->globals->getInt(self::CARD_LOCK_HEARTBEAT, 30);
        return $seconds > 0 ? $seconds : 30;
    }

    public function getEscrowKeyFingerprint(): string
    {
        return strtoupper(trim($this->globals->getString(self::ESCROW_KEY)));
    }

    public function isSensitiveNotesEnabled(): bool
    {
        return $this->globals->getBoolean(self::SENSITIVE_NOTES);
    }

    /**
     * Sensitive notes take effect only when the toggle is on and an escrow
     * fingerprint is configured.
     */
    public function isSensitiveNotesEffectivelyEnabled(): bool
    {
        return $this->isSensitiveNotesEnabled() && $this->getEscrowKeyFingerprint() !== '';
    }

    public function canEnableSensitiveNotes(): bool
    {
        return $this->getEscrowKeyFingerprint() !== '';
    }

    public function isAuditChainEnabled(): bool
    {
        return $this->globals->getBoolean(self::AUDIT_CHAIN);
    }

    public function isWotEnabled(): bool
    {
        return $this->globals->getBoolean(self::WOT_ENABLED);
    }

    public function getWotMaxHops(): int
    {
        $hops = $this->globals->getInt(self::WOT_MAX_HOPS, 2);
        return $hops >= 0 ? $hops : 2;
    }

    public function getWebAuthnRpId(): string
    {
        return trim($this->globals->getString(self::WEBAUTHN_RP_ID));
    }

    public function anySmartcardFeatureEnabled(): bool
    {
        return $this->isCardLoginEnabled()
            || $this->isWebAuthnEnabled()
            || $this->isCardLockEnabled()
            || $this->isSensitiveNotesEffectivelyEnabled()
            || $this->isAuditChainEnabled()
            || $this->isWotEnabled();
    }
}
