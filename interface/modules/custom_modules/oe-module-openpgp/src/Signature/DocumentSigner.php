<?php

/**
 * Signs document plaintext with the site key and persists the signature.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Signature;

use OpenEMR\Modules\OpenPgp\Crypto\SignerInterface;
use OpenEMR\Modules\OpenPgp\Key\SiteSigningKeyProviderInterface;

final readonly class DocumentSigner
{
    public function __construct(
        private SignerInterface $signer,
        private SiteSigningKeyProviderInterface $siteKeys,
        private SignatureRepositoryInterface $signatures,
    ) {
    }

    /**
     * @return SignatureRecord|null Null when no site key is configured (skip).
     */
    public function signDocument(int $documentId, string $plaintext): ?SignatureRecord
    {
        $key = $this->siteKeys->getSiteKey();
        if ($key === null) {
            return null;
        }
        $armored = $this->signer->signDetached($plaintext, $key->armoredSecretKey, $key->passphrase);
        return $this->signatures->store(new SignatureRecord(
            SignatureTargetType::Document,
            $documentId,
            $key->fingerprint,
            hash('sha3-512', $plaintext),
            $armored,
            null,
        ));
    }
}
