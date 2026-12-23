<?php

/**
 * Optionally attaches an OpenPGP signature after a successful e-sign insert.
 *
 * The checkbox value is supplied by the request bag (server mode). Unticked or
 * missing means no signature is created.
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
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\UserSigningKeyProviderInterface;
use OpenEMR\Modules\OpenPgp\Signature\EsignSigner;
use Symfony\Component\HttpFoundation\Request;

final readonly class EsignSignedListener
{
    public const REQUEST_FIELD = 'openpgp_also_sign';

    public function __construct(
        private EsignSigner $esignSigner,
        private UserSigningKeyProviderInterface $userKeys,
        private Request $request,
    ) {
    }

    public function __invoke(ESignSignedEvent $event): void
    {
        if (!$this->request->request->getBoolean(self::REQUEST_FIELD)) {
            return;
        }
        $userId = $event->getUserId();
        try {
            $key = $this->userKeys->getUserKey($userId);
        } catch (OpenPgpCryptoException) {
            $event->addWarning('OpenPGP e-sign was requested but the signing key could not be loaded.');
            return;
        }
        if ($key === null) {
            $event->addWarning(
                'OpenPGP e-sign was requested but this user has no server-side secret key.'
            );
            return;
        }
        $signatureId = $event->getSignatureId();
        if (!is_int($signatureId) && !ctype_digit($signatureId)) {
            $event->addWarning('OpenPGP e-sign was requested but the e-sign row id was invalid.');
            return;
        }
        try {
            $stored = $this->esignSigner->signEsign((int) $signatureId, $userId, $event->getData());
        } catch (OpenPgpCryptoException) {
            $event->addWarning('OpenPGP e-sign was requested but the signature could not be created.');
            return;
        }
        if ($stored === null) {
            $event->addWarning(
                'OpenPGP e-sign was requested but this user has no server-side secret key.'
            );
        }
    }
}
