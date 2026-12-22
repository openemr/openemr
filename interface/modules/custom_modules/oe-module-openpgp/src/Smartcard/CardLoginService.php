<?php

/**
 * Issues and verifies OpenPGP card login challenges.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use DateInterval;
use DateTimeImmutable;
use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;

final class CardLoginService
{
    public const PURPOSE = 'card';
    public const TTL_SECONDS = 120;

    public function __construct(
        private readonly ChallengeStoreInterface $challenges,
        private readonly ChallengeVerifierInterface $verifier,
        private readonly UserFingerprintLookupInterface $fingerprints,
    ) {
    }

    public function issue(int $userId, DateTimeImmutable $now): LoginChallenge
    {
        $id = bin2hex(random_bytes(16));
        $payload = 'openemr-card-login|' . $userId . '|' . $id . '|' . $now->format(DATE_ATOM);
        $challenge = new LoginChallenge(
            $id,
            $userId,
            self::PURPOSE,
            $payload,
            $now,
            $now->add(new DateInterval('PT' . self::TTL_SECONDS . 'S')),
        );
        $this->challenges->save($challenge);
        return $challenge;
    }

    public function verify(
        int $userId,
        string $challengeId,
        string $armoredSignature,
        DateTimeImmutable $now,
    ): CardLoginResult {
        $challenge = $this->challenges->find($challengeId);
        if ($challenge === null || $challenge->purpose !== self::PURPOSE) {
            return CardLoginResult::fail(CardLoginFailure::UnknownChallenge);
        }
        if ($challenge->userId !== $userId) {
            return CardLoginResult::fail(CardLoginFailure::WrongUser);
        }
        if ($challenge->isUsed()) {
            return CardLoginResult::fail(CardLoginFailure::AlreadyUsed);
        }
        if ($challenge->isExpired($now)) {
            return CardLoginResult::fail(CardLoginFailure::Expired);
        }
        $allowed = $this->fingerprints->fingerprintsForUser($userId);
        if ($allowed === []) {
            return CardLoginResult::fail(CardLoginFailure::NoRegisteredKey);
        }
        try {
            $fp = $this->verifier->verify($challenge->payload, $armoredSignature, $allowed);
        } catch (OpenPgpVerificationException $e) {
            if ($e->reason === VerificationFailureReason::UnknownKey) {
                return CardLoginResult::fail(CardLoginFailure::WrongKey);
            }
            return CardLoginResult::fail(CardLoginFailure::BadSignature);
        }
        $this->challenges->markUsed($challengeId, $now);
        return CardLoginResult::success($fp);
    }
}
