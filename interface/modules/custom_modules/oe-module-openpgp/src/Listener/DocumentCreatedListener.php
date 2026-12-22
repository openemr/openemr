<?php

/**
 * Signs newly stored documents when openpgp_sign_documents is enabled.
 *
 * Failures throw RuntimeException subclasses so core FailOpenEventDispatch
 * logs them without rolling back document storage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
use OpenEMR\Modules\OpenPgp\Signature\DocumentSigner;

final readonly class DocumentCreatedListener
{
    public function __construct(
        private DocumentSigner $documentSigner,
    ) {
    }

    public function __invoke(PatientDocumentCreatedEvent $event): void
    {
        $documentId = $event->getDocumentId();
        if (!is_int($documentId) && !ctype_digit($documentId)) {
            return;
        }
        $this->documentSigner->signDocument((int) $documentId, $event->getPlaintext());
    }
}
