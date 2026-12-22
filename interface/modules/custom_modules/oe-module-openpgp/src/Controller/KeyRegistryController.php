<?php

/**
 * Admin UI for OpenPGP key registry (upload, revoke, verify fingerprint).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Controller;

use DateTimeImmutable;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\DbKeyRegistry;
use OpenEMR\Modules\OpenPgp\Key\PublicKeyInspector;
use OpenEMR\Modules\OpenPgp\Key\SigningKeyMaterial;
use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Loader\FilesystemLoader;

final readonly class KeyRegistryController
{
    public function __construct(
        private DbKeyRegistry $keys,
        private PublicKeyInspector $inspector,
        private ClockInterface $clock,
    ) {
    }

    public static function fromGlobals(): self
    {
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        if ($gpg === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg binary required');
        }
        return new self(
            new DbKeyRegistry(ServiceContainer::getCrypto()),
            new PublicKeyInspector($gpg),
            ServiceContainer::getClock(),
        );
    }

    public function handle(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'super')) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $flash = '';
        $error = '';
        if ($request->isMethod('POST')) {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            try {
                $flash = $this->handlePost($request);
            } catch (OpenPgpCryptoException $e) {
                $error = 'OpenPGP key operation failed.';
                ServiceContainer::getLogger()->error('OpenPGP key registry action failed', [
                    'exception' => $e,
                ]);
            }
        }

        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(dirname(__DIR__, 2) . '/templates', 'openpgp');
        }
        $html = $twig->render('@openpgp/key_registry.html.twig', [
            'keys' => $this->keys->listForAdmin(),
            'flash' => $flash,
            'error' => $error,
            'csrf' => CsrfUtils::collectCsrfToken($session),
        ]);
        return new Response($html);
    }

    private function handlePost(Request $request): string
    {
        $action = $request->request->getString('action');
        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        return match ($action) {
            'upload_public' => $this->uploadPublic($request),
            'upload_site_secret' => $this->uploadSiteSecret($request),
            'revoke' => $this->revoke($request, $now),
            'verify' => $this->verify($request, $now),
            default => throw new OpenPgpCryptoException('OpenPGP operation failed: unknown action'),
        };
    }

    private function uploadPublic(Request $request): string
    {
        $armored = trim($request->request->getString('armored_public_key'));
        $userIdRaw = $request->request->getString('user_id');
        $userId = $userIdRaw !== '' && ctype_digit($userIdRaw) ? (int) $userIdRaw : null;
        $fp = $this->inspector->fingerprintFromArmored($armored);
        $this->keys->registerPublicKey($userId, $fp, $armored);
        return 'Registered public key ' . $fp;
    }

    private function uploadSiteSecret(Request $request): string
    {
        $pub = trim($request->request->getString('armored_public_key'));
        $sec = trim($request->request->getString('armored_secret_key'));
        // NFC so NFD-typed passphrases still unlock the imported secret key.
        $pass = PassphraseEncoding::nfc($request->request->getString('passphrase'));
        $fp = $this->inspector->fingerprintFromArmored($pub);
        $this->keys->upsertSiteKey(new SigningKeyMaterial($fp, $pub, $sec, $pass));
        return 'Stored site signing key ' . $fp;
    }

    private function revoke(Request $request, DateTimeImmutable $now): string
    {
        $fp = strtoupper($request->request->getString('fingerprint'));
        $this->keys->revokeKey($fp, $now);
        return 'Revoked ' . $fp;
    }

    private function verify(Request $request, DateTimeImmutable $now): string
    {
        $fp = strtoupper($request->request->getString('fingerprint'));
        $method = $request->request->getString('verification_method');
        if ($method === '') {
            $method = 'in_person';
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uidRaw = $session->get('authUserID');
        if (!is_int($uidRaw) && (!is_string($uidRaw) || !ctype_digit($uidRaw))) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no auth user');
        }
        $uid = (int) $uidRaw;
        if ($uid <= 0) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: no auth user');
        }
        $this->keys->recordFingerprintVerification($fp, $uid, $method, $now);
        return 'Verified fingerprint ' . $fp . ' via ' . $method;
    }
}
