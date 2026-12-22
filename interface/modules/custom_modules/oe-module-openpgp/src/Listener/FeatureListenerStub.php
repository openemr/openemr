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
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Named no-op handlers so Bootstrap can subscribe selectively per setting.
 */
final class FeatureListenerStub
{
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
    }

    public function onActionsRenderAnchor(GenericEvent $event): void
    {
    }

    public function onTransferMenu(GenericEvent $event): void
    {
    }
}
