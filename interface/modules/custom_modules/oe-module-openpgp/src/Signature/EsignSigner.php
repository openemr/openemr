<?php

/**
 * Optional OpenPGP signature for an e-sign row (server mode).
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
use OpenEMR\Modules\OpenPgp\Key\UserSigningKeyProviderInterface;
use OpenEMR\Modules\OpenPgp\Payload\CanonicalPayload;

final readonly class EsignSigner
{
    public function __construct(
        private SignerInterface $signer,
        private UserSigningKeyProviderInterface $userKeys,
        private SignatureRepositoryInterface $signatures,
    ) {
    }

    /**
     * @param array<mixed> $data
     * @return SignatureRecord|null Null when the user has no key (skip).
     */
    public function signEsign(int $signatureId, int $userId, array $data): ?SignatureRecord
    {
        $key = $this->userKeys->getUserKey($userId);
        if ($key === null) {
            return null;
        }
        $payload = CanonicalPayload::encode($data);
        $armored = $this->signer->signDetached($payload, $key->armoredSecretKey, $key->passphrase);
        return $this->signatures->store(new SignatureRecord(
            SignatureTargetType::Esign,
            $signatureId,
            $key->fingerprint,
            hash('sha3-512', $payload),
            $armored,
            $payload,
        ));
    }
}
