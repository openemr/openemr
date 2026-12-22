<?php

/**
 * OpenPGP module bootstrap. Settings and the key-registry menu always register.
 * Signing and verification listeners require a crypto backend. Email blocking
 * and transfer UI register from their settings even when no backend is present.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp;

use OpenEMR\Events\ESign\ESignFormRenderEvent;
use OpenEMR\Events\ESign\ESignSignedEvent;
use OpenEMR\Events\ESign\ESignVerifyEvent;
use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Listener\FeatureListenerStub;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Services\Globals\GlobalSetting;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
{
    public const MODULE_INSTALLATION_PATH = '/interface/modules/custom_modules/oe-module-openpgp';

    /** Custom event name reserved for secure-transfer menu/actions (Phase 6). */
    public const EVENT_TRANSFER_UI = 'openpgp.transfer.ui';

    private FeatureListenerStub $featureListeners;

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private OpenPgpModuleSettings $settings,
        private CryptoBackendDetector $cryptoBackend,
        private ?ModuleServices $services = null,
        ?FeatureListenerStub $featureListeners = null,
    ) {
        $this->featureListeners = $featureListeners ?? new FeatureListenerStub($settings);
    }

    public static function createDefault(EventDispatcherInterface $eventDispatcher): self
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        $detector = new CryptoBackendDetector();
        $services = null;
        if ($detector->isAvailable()) {
            try {
                $services = ModuleServices::create($detector, $settings);
            } catch (OpenPgpCryptoException) {
                $services = null;
            }
        }
        return new self($eventDispatcher, $settings, $detector, $services);
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(
            GlobalsInitializedEvent::EVENT_HANDLE,
            $this->addGlobalSettings(...),
        );
        $this->eventDispatcher->addListener(
            MenuEvent::MENU_UPDATE,
            $this->addKeyRegistryMenu(...),
        );

        $backendAvailable = $this->cryptoBackend->isAvailable();

        if ($backendAvailable && $this->settings->isSignDocumentsEnabled()) {
            $documentCreated = $this->featureListeners->onDocumentCreated(...);
            if ($this->services !== null) {
                $documentCreated = $this->services->documentCreated;
            }
            $this->eventDispatcher->addListener(
                PatientDocumentCreatedEvent::EVENT_NAME,
                $documentCreated,
            );
        }
        if ($backendAvailable && $this->settings->isEsignEnabled()) {
            $esignSigned = $this->featureListeners->onEsignSigned(...);
            if ($this->services !== null) {
                $esignSigned = $this->services->esignSigned;
            }
            $this->eventDispatcher->addListener(
                ESignSignedEvent::EVENT_NAME,
                $esignSigned,
            );
            if ($this->services !== null) {
                $this->eventDispatcher->addListener(
                    ESignFormRenderEvent::EVENT_NAME,
                    $this->services->esignFormCheckbox,
                );
            }
        }
        if ($backendAvailable && $this->settings->isShowVerificationEnabled()) {
            $integrity = $this->services?->integrityCheck;
            $esignVerify = $this->services?->esignVerify;
            $this->eventDispatcher->addListener(
                DocumentIntegrityCheckEvent::EVENT_NAME,
                $integrity ?? $this->featureListeners->onIntegrityCheck(...),
            );
            $this->eventDispatcher->addListener(
                ESignVerifyEvent::EVENT_NAME,
                $esignVerify ?? $this->featureListeners->onEsignVerify(...),
            );
            $this->eventDispatcher->addListener(
                PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
                $this->featureListeners->onActionsRenderAnchor(...),
            );
        }
        // Blocking unencrypted email does not require a working crypto backend.
        if ($this->settings->isEmailEncryptEnabled() || $this->settings->isBlockPlainEmailEnabled()) {
            $listener = $this->services?->emailEncrypt;
            $this->eventDispatcher->addListener(
                PatientDocumentBeforeEmailEvent::EVENT_NAME,
                $listener ?? $this->featureListeners->onBeforeEmail(...),
            );
        }
        if ($this->settings->isTransferEnabled()) {
            $this->eventDispatcher->addListener(
                self::EVENT_TRANSFER_UI,
                $this->featureListeners->onTransferMenu(...),
            );
        }
    }

    public function addKeyRegistryMenu(MenuEvent $event): MenuEvent
    {
        $menu = $event->getMenu();
        foreach ($menu as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }
            $menuId = is_string($item->menu_id ?? null) ? $item->menu_id : null;
            $label = is_string($item->label ?? null) ? $item->label : null;
            if ($menuId === 'admimg' || $label === 'Admin') {
                if (!isset($item->children) || !is_array($item->children)) {
                    $item->children = [];
                }
                $keysItem = new stdClass();
                $keysItem->requirement = 0;
                $keysItem->target = 'adm0';
                $keysItem->menu_id = 'openpgp_keys';
                $keysItem->label = xlt('OpenPGP keys');
                $keysItem->url = '/interface/modules/custom_modules/oe-module-openpgp/public/keys.php';
                $keysItem->children = [];
                $keysItem->acl_req = ['admin', 'super'];
                $item->children[] = $keysItem;

                if ($this->settings->isTransferEnabled()) {
                    $xferItem = new stdClass();
                    $xferItem->requirement = 0;
                    $xferItem->target = 'adm0';
                    $xferItem->menu_id = 'openpgp_transfer';
                    $xferItem->label = xlt('OpenPGP transfer');
                    $xferItem->url = '/interface/modules/custom_modules/oe-module-openpgp/public/transfer.php';
                    $xferItem->children = [];
                    $xferItem->acl_req = ['patients', 'docs'];
                    $item->children[] = $xferItem;
                }
                break;
            }
        }
        $event->setMenu($menu);
        return $event;
    }

    public function addGlobalSettings(GlobalsInitializedEvent $event): void
    {
        $service = $event->getGlobalsService();
        $service->createSection(OpenPgpModuleSettings::SECTION);

        $availability = $this->cryptoBackend->describeAvailability();
        $service->appendToSection(
            OpenPgpModuleSettings::SECTION,
            'openpgp_backend_status',
            new GlobalSetting(
                xlt('OpenPGP backend status'),
                GlobalSetting::DATA_TYPE_TEXT,
                $availability,
                xlt('Detected crypto backends for this server. Features cannot be used until PECL gnupg or gpg 2.2+ is available.'),
                false
            )
        );

        foreach (OpenPgpModuleSettings::globalSettingDefinitions() as $key => $config) {
            $value = $this->settingsValue($key, $config['default']);
            [$title, $description] = $this->translatedSettingCopy($key);
            $service->appendToSection(
                OpenPgpModuleSettings::SECTION,
                $key,
                new GlobalSetting(
                    $title,
                    $config['type'],
                    $value,
                    $description,
                    false
                )
            );
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function translatedSettingCopy(string $key): array
    {
        // xlt()/xl() require literal-string arguments for the translation extractor.
        return match ($key) {
            OpenPgpModuleSettings::SIGN_DOCUMENTS => [
                xlt('Sign new documents with the site OpenPGP key'),
                xlt('When on, newly stored documents are signed with the site key (fail-open if signing fails).'),
            ],
            OpenPgpModuleSettings::ESIGN_ENABLED => [
                xlt('Offer OpenPGP signature in e-sign dialog'),
                xlt('Shows an optional Also sign with my OpenPGP key checkbox when the clinician has a registered key.'),
            ],
            OpenPgpModuleSettings::SHOW_VERIFICATION => [
                xlt('Show signature verification status'),
                xlt('Display signature status and a Verify signature action on documents and e-signs.'),
            ],
            OpenPgpModuleSettings::TRANSFER_ENABLED => [
                xlt('Enable secure OpenPGP transfer (USB / email)'),
                xlt('Adds Send securely export/import using encrypted OpenPGP packages.'),
            ],
            OpenPgpModuleSettings::EMAIL_ENCRYPT => [
                xlt('Encrypt document email attachments'),
                xlt('When the recipient has a verified key, encrypt the ordinary Send document by email attachment.'),
            ],
            OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => [
                xlt('Block unencrypted document email'),
                xlt('Refuse plaintext document email. Requires Encrypt document email attachments to be on.'),
            ],
            OpenPgpModuleSettings::PASSWORD_FALLBACK => [
                xlt('Allow password-protected packages'),
                xlt('Permit symmetrically encrypted packages for recipients without a verified key. Requires a reviewed passphrase word list; otherwise unavailable.'),
            ],
            OpenPgpModuleSettings::UNSIGNED_IS_FAILURE => [
                xlt('Treat unsigned documents as verification failure'),
                xlt('When off (default), unsigned documents show as not signed (neutral). When on, they count as failed verification.'),
            ],
            OpenPgpModuleSettings::KEY_MODE => [
                xlt('OpenPGP key mode'),
                xlt('server only. Browser and hybrid key modes are not implemented. Default: server.'),
            ],
            OpenPgpModuleSettings::SYMMETRIC_AEAD_GNUPG24 => [
                xlt('Recipient uses GnuPG >= 2.4 (AEAD packages)'),
                xlt('When off (default), password packages use AES-256 with max iterated-salted S2K for wide interoperability. When on, packages may use AEAD (GnuPG 2.4+ recipients). The GnuPG CLI cannot request Argon2 S2K.'),
            ],
            OpenPgpModuleSettings::PASSPHRASE_LANGUAGE => [
                xlt('Passphrase word list language'),
                xlt('Diceware passphrase language (independent of UI language). Only languages with status reviewed and enough words are offered (e.g. en-US).'),
            ],
            default => ['', ''],
        };
    }

    private function settingsValue(string $key, string $default): string
    {
        // Read through the typed settings object where possible; fall back to default.
        return match ($key) {
            OpenPgpModuleSettings::SIGN_DOCUMENTS => $this->settings->isSignDocumentsEnabled() ? '1' : $default,
            OpenPgpModuleSettings::ESIGN_ENABLED => $this->settings->isEsignEnabled() ? '1' : $default,
            OpenPgpModuleSettings::SHOW_VERIFICATION => $this->settings->isShowVerificationEnabled() ? '1' : $default,
            OpenPgpModuleSettings::TRANSFER_ENABLED => $this->settings->isTransferEnabled() ? '1' : $default,
            OpenPgpModuleSettings::EMAIL_ENCRYPT => $this->settings->isEmailEncryptEnabled() ? '1' : $default,
            OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => $this->settings->isBlockPlainEmailEnabled() ? '1' : $default,
            OpenPgpModuleSettings::PASSWORD_FALLBACK => $this->settings->isPasswordFallbackEnabled() ? '1' : $default,
            OpenPgpModuleSettings::UNSIGNED_IS_FAILURE => $this->settings->isUnsignedFailure() ? '1' : $default,
            OpenPgpModuleSettings::KEY_MODE => $this->settings->getKeyMode(),
            OpenPgpModuleSettings::SYMMETRIC_AEAD_GNUPG24 => $this->settings->preferSymmetricAeadForGnuPg24Recipients() ? '1' : $default,
            OpenPgpModuleSettings::PASSPHRASE_LANGUAGE => $this->settings->getPassphraseLanguageCode(),
            default => $default,
        };
    }
}
