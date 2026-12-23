<?php

/**
 * Placeholder listeners registered when a feature setting is on.
 * Real crypto handlers arrive in later phases; stubs prove subscription gating.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\Events\ESign\ESignSignedEvent;
use OpenEMR\Events\ESign\ESignVerifyEvent;
use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Named handlers so Bootstrap can subscribe selectively per setting.
 * Email blocking stays active even when no crypto backend is available.
 */
final readonly class FeatureListenerStub
{
    public function __construct(
        private ?OpenPgpModuleSettings $settings = null,
    ) {
    }

    public function onDocumentCreated(PatientDocumentCreatedEvent $event): void
    {
    }

    public function onEsignSigned(ESignSignedEvent $event): void
    {
    }

    public function onIntegrityCheck(DocumentIntegrityCheckEvent $event): void
    {
    }

    public function onEsignVerify(ESignVerifyEvent $event): void
    {
    }

    public function onBeforeEmail(PatientDocumentBeforeEmailEvent $event): void
    {
        if ($this->settings === null) {
            return;
        }
        $encrypt = $this->settings->isEmailEncryptEnabled();
        $block = $this->settings->isBlockPlainEmailEnabled();
        if (!$encrypt && !$block) {
            return;
        }
        if ($block) {
            $event->cancel(
                'Unencrypted document email is blocked: OpenPGP encryption is unavailable.'
            );
            return;
        }
        $event->addWarning(
            'Document emailed without OpenPGP encryption: crypto backend is unavailable.'
        );
    }

    public function onActionsRenderAnchor(GenericEvent $event): void
    {
    }

    public function onTransferMenu(GenericEvent $event): void
    {
    }
}
