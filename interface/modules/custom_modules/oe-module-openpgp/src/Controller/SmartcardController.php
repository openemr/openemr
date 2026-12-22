<?php

/**
 * HTTP handlers for card login, WebAuthn, lock heartbeat, notes, and admin.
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
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OpenPgp\Audit\AuditChainService;
use OpenEMR\Modules\OpenPgp\Audit\DbAuditChainStore;
use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
use OpenEMR\Modules\OpenPgp\Crypto\GpgBinarySigner;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Key\DbKeyRegistry;
use OpenEMR\Modules\OpenPgp\Key\PublicKeyInspector;
use OpenEMR\Modules\OpenPgp\Notes\DbSensitiveNoteStore;
use OpenEMR\Modules\OpenPgp\Notes\GpgNoteEncryptor;
use OpenEMR\Modules\OpenPgp\Notes\SensitiveNoteService;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Smartcard\CardLockService;
use OpenEMR\Modules\OpenPgp\Smartcard\CardLoginService;
use OpenEMR\Modules\OpenPgp\Smartcard\DbChallengeStore;
use OpenEMR\Modules\OpenPgp\Smartcard\DbUserFingerprintLookup;
use OpenEMR\Modules\OpenPgp\Smartcard\DbUserSecurityStore;
use OpenEMR\Modules\OpenPgp\Smartcard\GpgChallengeVerifier;
use OpenEMR\Modules\OpenPgp\Smartcard\SessionGate;
use OpenEMR\Modules\OpenPgp\Smartcard\SmartcardRuntime;
use OpenEMR\Modules\OpenPgp\Smartcard\UserSecurityPreferences;
use OpenEMR\Modules\OpenPgp\WebAuthn\DbWebAuthnStore;
use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnAssertionVerifier;
use OpenEMR\Modules\OpenPgp\WebAuthn\WebAuthnService;
use OpenEMR\Modules\OpenPgp\Wot\CertificationGpgVerifier;
use OpenEMR\Modules\OpenPgp\Wot\CertificationRecord;
use OpenEMR\Modules\OpenPgp\Wot\DbWotStore;
use OpenEMR\Modules\OpenPgp\Wot\TrustNetworkReport;
use OpenEMR\Modules\OpenPgp\Wot\TrustPolicy;
use OpenEMR\Modules\OpenPgp\Wot\WotAccessService;
use OpenEMR\Modules\OpenPgp\Wot\WotPolicyEngine;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Loader\FilesystemLoader;

final readonly class SmartcardController
{
    public function __construct(
        private OpenPgpModuleSettings $settings,
    ) {
    }

    public static function fromGlobals(): self
    {
        return new self(OpenPgpModuleSettings::fromGlobals());
    }

    public function cardLogin(Request $request): Response
    {
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        $now = new DateTimeImmutable('now');
        $service = $this->cardLoginService();
        $error = '';
        if ($request->isMethod('POST')) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            $result = $service->verify(
                $userId,
                $request->request->getString('challenge_id'),
                $request->request->getString('signature'),
                $now,
            );
            if ($result->ok) {
                SmartcardRuntime::markCardStepPassed($userId);
                $this->maybeAudit('card-login user=' . $userId);
                $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
                return new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_FOUND, ['Location' => $webRoot . '/interface/main/tabs/main.php']);
            }
            $error = 'Card verification failed.';
        }
        $challenge = $service->issue($userId, $now);
        $webauthnChallenge = null;
        if ($this->settings->isWebAuthnEnabled()) {
            $webauthnChallenge = $this->webauthnService()->issue($userId, $now);
        }
        return $this->render('card_login.html.twig', [
            'payload' => $challenge->payload,
            'challenge_id' => $challenge->id,
            'webauthn_challenge' => $webauthnChallenge->payload ?? '',
            'webauthn_enabled' => $this->settings->isWebAuthnEnabled(),
            'card_login_enabled' => $this->settings->isCardLoginEnabled(),
            'error' => $error,
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
        ]);
    }

    public function cardVerify(Request $request): Response
    {
        return $this->cardLogin($request);
    }

    public function webauthn(Request $request): Response
    {
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->settings->isWebAuthnEnabled()) {
            return new Response('Not Found', \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if ($request->isMethod('POST')) {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            $action = $request->request->getString('action');
            if ($action === 'register') {
                try {
                    $this->webauthnService()->registerFromAttestation(
                        $userId,
                        $request->request->getString('challenge_id'),
                        $request->request->getString('client_data_json'),
                        WebAuthnAssertionVerifier::base64UrlDecode($request->request->getString('attestation_object')),
                        new DateTimeImmutable('now'),
                    );
                } catch (OpenPgpCryptoException $e) {
                    ServiceContainer::getLogger()->error('OpenPGP WebAuthn registration failed', ['exception' => $e]);
                    return new Response('failed', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
                }
                $this->maybeAudit('webauthn-register user=' . $userId);
                return new Response('registered');
            }
            $result = $this->webauthnService()->verifyAssertion(
                $userId,
                $request->request->getString('challenge_id'),
                $request->request->getString('credential_id'),
                $request->request->getString('client_data_json'),
                WebAuthnAssertionVerifier::base64UrlDecode($request->request->getString('authenticator_data')),
                WebAuthnAssertionVerifier::base64UrlDecode($request->request->getString('signature')),
                new DateTimeImmutable('now'),
            );
            if ($result->ok) {
                SmartcardRuntime::markCardStepPassed($userId);
                return new Response('ok');
            }
            return new Response('failed', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }
        return new Response('Method Not Allowed', \Symfony\Component\HttpFoundation\Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function heartbeat(Request $request): Response
    {
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        $present = $request->request->getString('present') === '1'
            || $request->query->getString('present') === '1';
        $settings = $this->settings;
        $users = new DbUserSecurityStore();
        $lock = new CardLockService($settings, $users, new SessionGate($settings));
        $ok = $lock->heartbeat($userId, new DateTimeImmutable('now'), $present);
        if (!$ok) {
            return new Response('locked', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        return new Response('ok');
    }

    public function lock(Request $request): Response
    {
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        $users = new DbUserSecurityStore();
        $prefs = $users->get($userId);
        $users->save($prefs->withHeartbeat(null));
        SmartcardRuntime::endSession();
    }

    public function registerCard(Request $request): Response
    {
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        $flash = '';
        $error = '';
        if ($request->isMethod('POST')) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            try {
                $detector = new CryptoBackendDetector();
                $gpg = $detector->findGpgBinary();
                if ($gpg === null) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: gpg required');
                }
                $armored = trim($request->request->getString('armored_public_key'));
                $typedFp = strtoupper(str_replace([' ', "\t", "\n", "\r"], '', $request->request->getString('fingerprint')));
                $inspector = new PublicKeyInspector($gpg);
                $fp = $inspector->fingerprintFromArmored($armored);
                if ($typedFp === '' || $typedFp !== $fp) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: fingerprint mismatch');
                }
                $keys = new DbKeyRegistry(ServiceContainer::getCrypto());
                $keys->registerPublicKey($userId, $fp, $armored);
                $keys->recordFingerprintVerification($fp, $userId, 'card_import', new DateTimeImmutable('now'));
                $flash = 'Registered card key ' . $fp;
                $this->maybeAudit('card-register user=' . $userId . ' fp=' . $fp);
            } catch (OpenPgpCryptoException $e) {
                $error = 'Card key registration failed.';
                ServiceContainer::getLogger()->error('OpenPGP card registration failed', ['exception' => $e]);
            }
        }
        $webauthnChallenge = '';
        if ($this->settings->isWebAuthnEnabled()) {
            $webauthnChallenge = $this->webauthnService()->issueRegistration($userId, new DateTimeImmutable('now'))->payload;
        }
        return $this->render('card_register.html.twig', [
            'flash' => $flash,
            'error' => $error,
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
            'webauthn_enabled' => $this->settings->isWebAuthnEnabled(),
            'webauthn_challenge' => $webauthnChallenge,
        ]);
    }

    public function userSecurity(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'users') && !AclMain::aclCheckCore('admin', 'super')) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }
        $userId = $request->query->getInt('user_id');
        if ($userId <= 0) {
            $userId = $request->request->getInt('user_id');
        }
        $store = new DbUserSecurityStore();
        $flash = '';
        if ($request->isMethod('POST') && $userId > 0) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            $current = $store->get($userId);
            $store->save(new UserSecurityPreferences(
                $userId,
                $request->request->getString('card_login_enabled') === '1',
                $request->request->getString('webauthn_enabled') === '1',
                $request->request->getString('card_lock_enabled') === '1',
                $request->request->getString('password_only') === '1',
                $current->lastHeartbeat,
                $request->request->getString('two_hop_verified') === '1',
                $current->wotRevoked,
            ));
            $flash = 'Saved.';
            $this->maybeAudit('user-security user=' . $userId);
        }
        $prefs = $userId > 0 ? $store->get($userId) : new UserSecurityPreferences(0);
        return $this->render('user_security.html.twig', [
            'user_id' => $userId,
            'prefs' => $prefs,
            'flash' => $flash,
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
        ]);
    }

    public function sensitiveNote(Request $request): Response
    {
        $settings = $this->settings;
        if (!$settings->isSensitiveNotesEnabled()) {
            return new Response('Not Found', \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
        }
        if (!$settings->canEnableSensitiveNotes()) {
            return $this->render('sensitive_note.html.twig', [
                'error' => 'Sensitive notes require an institutional escrow key.',
                'notes' => [],
                'csrf' => '',
                'pid' => 0,
            ]);
        }
        $userId = SmartcardRuntime::currentUserId();
        $pidRaw = OEGlobalsBag::getInstance()->get('pid');
        $pid = is_int($pidRaw) ? $pidRaw : (is_string($pidRaw) && ctype_digit($pidRaw) ? (int) $pidRaw : 0);
        if ($userId <= 0 || $pid <= 0) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED);
        }
        $error = '';
        $flash = '';
        $fps = (new DbUserFingerprintLookup())->fingerprintsForUser($userId);
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        if ($gpg === null) {
            return new Response('OpenPGP unavailable', \Symfony\Component\HttpFoundation\Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $service = new SensitiveNoteService(
            $settings,
            new DbKeyRegistry(ServiceContainer::getCrypto()),
            new GpgNoteEncryptor($gpg),
            new DbSensitiveNoteStore(),
        );
        if ($request->isMethod('POST')) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            try {
                if ($fps === []) {
                    throw new OpenPgpCryptoException('OpenPGP operation failed: author key required');
                }
                $service->create($pid, $userId, $request->request->getString('note'), $fps[0]);
                $flash = 'Note stored.';
                $this->maybeAudit('sensitive-note pid=' . $pid);
            } catch (OpenPgpCryptoException $e) {
                $error = 'Could not store the sensitive note.';
                ServiceContainer::getLogger()->error('OpenPGP sensitive note failed', ['exception' => $e]);
            }
        }
        return $this->render('sensitive_note.html.twig', [
            'error' => $error,
            'flash' => $flash,
            'notes' => $service->listForPatient($pid),
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
            'pid' => $pid,
        ]);
    }

    public function wotAdmin(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'super')) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }
        $store = new DbWotStore();
        $flash = '';
        $error = '';
        if ($request->isMethod('POST')) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            $action = $request->request->getString('action');
            try {
                $flash = $this->handleWotPost($request, $store, $action);
            } catch (OpenPgpCryptoException $e) {
                $error = 'Web of Trust action failed.';
                ServiceContainer::getLogger()->error('OpenPGP WoT action failed', ['exception' => $e]);
            }
        }
        $now = new DateTimeImmutable('now');
        $report = (new TrustNetworkReport())->build($store->anchors(), $store->certifications(), $now);
        return $this->render('wot_admin.html.twig', [
            'anchors' => $store->anchors(),
            'certs' => $store->certifications(),
            'log' => $store->accessLog(),
            'policy' => $store->policy(),
            'flash' => $flash,
            'error' => $error,
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
            'report' => $report,
            'break_glass' => $store->flaggedBreakGlass(),
        ]);
    }

    public function smartcardAdmin(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'super')) {
            return new Response('Unauthorized', \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN);
        }
        $flash = '';
        if ($request->isMethod('POST')) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $session)) {
                return new Response('CSRF failed', \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST);
            }
            if ($request->request->getString('action') === 'sign_audit' && $this->settings->isAuditChainEnabled()) {
                $flash = $this->signAuditChain();
            }
        }
        $chain = new AuditChainService(new DbAuditChainStore());
        return $this->render('smartcard_admin.html.twig', [
            'flash' => $flash,
            'chain_ok' => $this->settings->isAuditChainEnabled() ? $chain->verify() : true,
            'csrf' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
            'settings' => $this->settings,
        ]);
    }

    private function handleWotPost(Request $request, DbWotStore $store, string $action): string
    {
        $now = new DateTimeImmutable('now');
        $adminId = SmartcardRuntime::currentUserId();
        return match ($action) {
            'add_anchor' => $this->addAnchor($request, $store),
            'save_policy' => $this->savePolicy($request, $store),
            'grant' => $this->grant($request, $store, $adminId),
            'revoke_user' => $this->revokeUser($request, $adminId, $now),
            'break_glass' => $this->breakGlass($request, $adminId),
            'certify' => $this->certify($request, $store),
            'two_hop' => $this->twoHop($request),
            default => throw new OpenPgpCryptoException('OpenPGP operation failed: unknown wot action'),
        };
    }

    private function addAnchor(Request $request, DbWotStore $store): string
    {
        $fp = strtoupper($request->request->getString('fingerprint'));
        $store->addAnchor($fp, $request->request->getString('label'));
        $this->maybeAudit('wot-anchor ' . $fp);
        return 'Anchor added.';
    }

    private function savePolicy(Request $request, DbWotStore $store): string
    {
        $store->savePolicy(new TrustPolicy(
            max(1, $request->request->getInt('min_signers')),
            max(0, $request->request->getInt('max_hops')),
            $request->request->getString('require_two_hop_verification') === '1',
        ));
        return 'Policy saved.';
    }

    private function grant(Request $request, DbWotStore $store, int $adminId): string
    {
        $expiresRaw = trim($request->request->getString('expires_at'));
        $expires = null;
        if ($expiresRaw !== '') {
            try {
                $expires = new DateTimeImmutable($expiresRaw);
            } catch (\Throwable $e) {
                throw OpenPgpCryptoException::fromThrowable($e, 'grant expiry');
            }
        }
        $store->grantPatient(
            $request->request->getInt('user_id'),
            $request->request->getInt('pid'),
            $adminId,
            $request->request->getString('reason'),
            $expires,
        );
        return 'Grant stored.';
    }

    private function revokeUser(Request $request, int $adminId, DateTimeImmutable $now): string
    {
        $userId = $request->request->getInt('user_id');
        (new DbUserSecurityStore())->revokeWot($userId, $adminId, $now);
        $this->maybeAudit('wot-revoke user=' . $userId);
        return 'Web of Trust access revoked.';
    }

    private function breakGlass(Request $request, int $adminId): string
    {
        $userId = $request->request->getInt('user_id');
        $pid = $request->request->getInt('pid');
        $reason = $request->request->getString('reason');
        $service = new WotAccessService(
            $this->settings,
            new DbWotStore(),
            new WotPolicyEngine(),
            new DbUserFingerprintLookup(),
            new DbUserSecurityStore(),
        );
        $service->breakGlass($userId > 0 ? $userId : $adminId, $pid, $reason);
        $this->maybeAudit('break-glass pid=' . $pid . ' reason=' . $reason);
        $this->notifyBreakGlass($pid, $reason);
        return 'Break-glass recorded, notified, and flagged for review.';
    }

    private function certify(Request $request, DbWotStore $store): string
    {
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        if ($gpg === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg required');
        }
        $signedKey = trim($request->request->getString('signed_key_armored'));
        $signerKey = trim($request->request->getString('signer_public_armored'));
        $verified = (new CertificationGpgVerifier($gpg))->verifySignedKey($signedKey, $signerKey);
        $record = new CertificationRecord($verified['signer'], $verified['signed'], $verified['notations']);
        $armoredSignature = trim($request->request->getString('armored_signature'));
        if ($armoredSignature === '') {
            $armoredSignature = $signedKey;
        }
        $store->storeVerifiedCertification($record, $armoredSignature, $signedKey);
        $this->maybeAudit('wot-certify ' . $verified['signer'] . ' -> ' . $verified['signed']);
        return 'Certification stored.';
    }

    private function twoHop(Request $request): string
    {
        $userId = $request->request->getInt('user_id');
        $store = new DbUserSecurityStore();
        $current = $store->get($userId);
        $store->save(new UserSecurityPreferences(
            $userId,
            $current->cardLoginEnabled,
            $current->webauthnEnabled,
            $current->cardLockEnabled,
            $current->passwordOnly,
            $current->lastHeartbeat,
            true,
            $current->wotRevoked,
        ));
        return 'Two-hop verification recorded.';
    }

    private function signAuditChain(): string
    {
        $chainStore = new DbAuditChainStore();
        $chain = new AuditChainService($chainStore);
        if (!$chain->verify()) {
            return 'Audit chain verification failed.';
        }
        $last = $chainStore->last();
        if ($last === null) {
            return 'No audit entries.';
        }
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        if ($gpg === null) {
            return 'gpg unavailable.';
        }
        $keys = new DbKeyRegistry(ServiceContainer::getCrypto());
        $site = $keys->getSiteKey();
        if ($site === null) {
            return 'Site signing key missing.';
        }
        $sig = (new GpgBinarySigner($gpg))->signDetached($last->entryHash, $site->armoredSecretKey, $site->passphrase);
        $chainStore->attachSignature($last->id, $sig);
        return 'Audit chain head signed.';
    }

    private function cardLoginService(): CardLoginService
    {
        $detector = new CryptoBackendDetector();
        $gpg = $detector->findGpgBinary();
        $keys = new DbKeyRegistry(ServiceContainer::getCrypto());
        if ($gpg === null) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: gpg required for card login');
        }
        $verifier = new GpgChallengeVerifier($gpg, $keys);
        return new CardLoginService(new DbChallengeStore(), $verifier, new DbUserFingerprintLookup());
    }

    private function webauthnService(): WebAuthnService
    {
        $rpId = $this->settings->getWebAuthnRpId();
        if ($rpId === '') {
            $rpId = OEGlobalsBag::getInstance()->getString('server_name', 'localhost');
            if ($rpId === '') {
                $rpId = 'localhost';
            }
        }
        return new WebAuthnService(
            new DbChallengeStore(),
            new DbWebAuthnStore(),
            new WebAuthnAssertionVerifier(),
            $rpId,
        );
    }

    private function notifyBreakGlass(int $pid, string $reason): void
    {
        if (!function_exists('sendReminder')) {
            $reminderLib = OEGlobalsBag::getInstance()->getString('srcdir') . '/dated_reminder_functions.php';
            if (is_readable($reminderLib)) {
                require_once $reminderLib;
            }
        }
        if (!function_exists('sendReminder')) {
            return;
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $from = $session->get('authUser');
        if (!is_string($from) || $from === '') {
            return;
        }
        sendReminder(
            [$from],
            $from,
            'OpenPGP break-glass access for pid ' . $pid . ' flagged for review: ' . $reason,
            (new DateTimeImmutable('now'))->format('Y-m-d'),
            $pid,
            1,
        );
    }

    private function maybeAudit(string $payload): void
    {
        if (!$this->settings->isAuditChainEnabled()) {
            return;
        }
        (new AuditChainService(new DbAuditChainStore()))->append($payload);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(string $template, array $vars): Response
    {
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(dirname(__DIR__, 2) . '/templates', 'openpgp');
        }
        return new Response($twig->render('@openpgp/' . $template, $vars));
    }
}
