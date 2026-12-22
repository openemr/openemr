<?php

/**
 * Registers FIDO2 credentials and verifies login assertions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

use DateInterval;
use DateTimeImmutable;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use OpenEMR\Modules\OpenPgp\Smartcard\ChallengeStoreInterface;
use OpenEMR\Modules\OpenPgp\Smartcard\LoginChallenge;

final class WebAuthnService
{
    public const PURPOSE = 'webauthn';
    public const PURPOSE_REGISTER = 'webauthn-reg';
    public const TTL_SECONDS = 120;

    public function __construct(
        private readonly ChallengeStoreInterface $challenges,
        private readonly WebAuthnStoreInterface $credentials,
        private readonly WebAuthnAssertionVerifier $verifier,
        private readonly string $rpId,
        private readonly WebAuthnRegistrationVerifier $registrationVerifier = new WebAuthnRegistrationVerifier(),
    ) {
    }

    public function issue(int $userId, DateTimeImmutable $now): LoginChallenge
    {
        return $this->issuePurpose($userId, $now, self::PURPOSE);
    }

    public function issueRegistration(int $userId, DateTimeImmutable $now): LoginChallenge
    {
        return $this->issuePurpose($userId, $now, self::PURPOSE_REGISTER);
    }

    public function register(int $userId, string $credentialId, string $publicKeyPem): void
    {
        if ($credentialId === '' || $publicKeyPem === '') {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn registration');
        }
        $this->credentials->save(new WebAuthnCredential($userId, $credentialId, $publicKeyPem, 0));
    }

    public function registerFromAttestation(
        int $userId,
        string $challengeId,
        string $clientDataJson,
        string $attestationObject,
        DateTimeImmutable $now,
        ?string $origin = null,
    ): void {
        $challenge = $this->challenges->find($challengeId);
        if ($challenge === null || $challenge->purpose !== self::PURPOSE_REGISTER) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn register challenge');
        }
        if ($challenge->userId !== $userId || $challenge->isUsed() || $challenge->isExpired($now)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn register challenge state');
        }
        $parsed = $this->registrationVerifier->verify(
            $clientDataJson,
            $attestationObject,
            $challenge->payload,
            $this->rpId,
            $origin,
        );
        $this->register($userId, $parsed['credentialId'], $parsed['publicKeyPem']);
        $this->challenges->markUsed($challengeId, $now);
    }

    private function issuePurpose(int $userId, DateTimeImmutable $now, string $purpose): LoginChallenge
    {
        $raw = random_bytes(32);
        $id = WebAuthnAssertionVerifier::base64UrlEncode($raw);
        $challenge = new LoginChallenge(
            $id,
            $userId,
            $purpose,
            $id,
            $now,
            $now->add(new DateInterval('PT' . self::TTL_SECONDS . 'S')),
        );
        $this->challenges->save($challenge);
        return $challenge;
    }

    public function verifyAssertion(
        int $userId,
        string $challengeId,
        string $credentialId,
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        DateTimeImmutable $now,
        ?string $origin = null,
    ): WebAuthnResult {
        $challenge = $this->challenges->find($challengeId);
        if ($challenge === null || $challenge->purpose !== self::PURPOSE) {
            return WebAuthnResult::fail(WebAuthnFailure::UnknownChallenge);
        }
        if ($challenge->userId !== $userId) {
            return WebAuthnResult::fail(WebAuthnFailure::WrongUser);
        }
        if ($challenge->isUsed() || $challenge->isExpired($now)) {
            return WebAuthnResult::fail(
                $challenge->isUsed() ? WebAuthnFailure::Replay : WebAuthnFailure::Expired
            );
        }
        $cred = $this->credentials->findByCredentialId($credentialId);
        if ($cred === null || $cred->revoked) {
            return WebAuthnResult::fail(WebAuthnFailure::UnknownCredential);
        }
        if ($cred->userId !== $userId) {
            return WebAuthnResult::fail(WebAuthnFailure::WrongUser);
        }
        try {
            $signCount = $this->verifier->verify(
                $clientDataJson,
                $authenticatorData,
                $signature,
                $cred->publicKeyPem,
                $challenge->payload,
                $this->rpId,
                $origin,
            );
        } catch (OpenPgpCryptoException) {
            return WebAuthnResult::fail(WebAuthnFailure::BadAssertion);
        }
        if ($cred->signCount > 0 && $signCount <= $cred->signCount) {
            return WebAuthnResult::fail(WebAuthnFailure::Replay);
        }
        $this->credentials->save($cred->withSignCount($signCount));
        $this->challenges->markUsed($challengeId, $now);
        return WebAuthnResult::success();
    }
}
