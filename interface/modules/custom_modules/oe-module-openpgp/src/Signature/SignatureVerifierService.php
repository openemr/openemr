<?php

/**
 * Resolve verification status for a stored OpenPGP signature target.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Signature;

use OpenEMR\Modules\OpenPgp\Crypto\VerifierInterface;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final readonly class SignatureVerifierService
{
    public function __construct(
        private SignatureRepositoryInterface $signatures,
        private VerifierInterface $verifier,
        private KeyRegistryInterface $registry,
        private OpenPgpModuleSettings $settings,
    ) {
    }

    public function statusForDocument(int $documentId, string $plaintext): VerificationStatus
    {
        return $this->status(SignatureTargetType::Document, $documentId, $plaintext);
    }

    public function statusForEsign(int $signatureId, string $canonicalPayload): VerificationStatus
    {
        return $this->status(SignatureTargetType::Esign, $signatureId, $canonicalPayload);
    }

    private function status(SignatureTargetType $type, int $targetId, string $payload): VerificationStatus
    {
        $rows = $this->signatures->findByTarget($type, $targetId);
        if ($rows === []) {
            return $this->settings->isUnsignedFailure()
                ? VerificationStatus::Failed
                : VerificationStatus::NotSigned;
        }
        foreach ($rows as $row) {
            try {
                $this->verifier->verifyDetached($payload, $row->armoredSignature, $this->registry);
            } catch (OpenPgpVerificationException) {
                return VerificationStatus::Failed;
            }
        }
        return VerificationStatus::Valid;
    }
}
