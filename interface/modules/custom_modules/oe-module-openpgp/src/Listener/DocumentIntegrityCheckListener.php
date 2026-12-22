<?php

/**
 * Appends OpenPGP signature status to document integrity-check messages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
use OpenEMR\Modules\OpenPgp\Signature\SignatureVerifierService;
use OpenEMR\Modules\OpenPgp\Signature\VerificationStatus;

final class DocumentIntegrityCheckListener
{
    /** @var callable(int): string */
    private $plaintextLoader;

    /**
     * @param callable(int $documentId): string $plaintextLoader
     */
    public function __construct(
        private readonly SignatureVerifierService $verifier,
        callable $plaintextLoader,
    ) {
        $this->plaintextLoader = $plaintextLoader;
    }

    public function __invoke(DocumentIntegrityCheckEvent $event): void
    {
        $documentId = $event->getDocumentId();
        if (!is_int($documentId) && !ctype_digit($documentId)) {
            return;
        }
        $id = (int) $documentId;
        $plaintext = ($this->plaintextLoader)($id);
        $status = $this->verifier->statusForDocument($id, $plaintext);
        // Literal English for now; UI Twig will wrap with xlt when rendered.
        $event->appendMessage(match ($status) {
            VerificationStatus::Valid => 'OpenPGP signature: valid',
            VerificationStatus::Failed => 'OpenPGP signature: failed',
            VerificationStatus::NotSigned => 'OpenPGP signature: not signed',
        });
    }
}
