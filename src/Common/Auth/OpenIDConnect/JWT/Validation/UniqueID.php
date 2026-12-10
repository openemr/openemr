<?php

/**
 * UniqueID.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\JWT\Validation;

use Lcobucci\JWT\Token;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Logging\OAuthLogContext;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Rejects a client assertion whose jti the issuing client has already used.
 * The lookup is scoped to the iss claim, which IssuedBy pins to the client.
 */
class UniqueID implements Constraint
{
    private readonly ClockInterface $clock;
    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly JWTRepository $jwtRepository,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock = $clock ?? ServiceContainer::getClock();
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    /** @throws ConstraintViolation */
    public function assert(Token $token): void
    {
        if (!$token instanceof UnencryptedToken) {
            throw new ConstraintViolation('jti check requires an unencrypted JWT');
        }
        $claims = $token->claims();
        $jti = $claims->get('jti');
        if (!is_string($jti) || $jti === '') {
            throw new ConstraintViolation('jti claim is required for JWT');
        }
        if (strlen($jti) > JWTRepository::MAX_JTI_LENGTH) {
            throw new ConstraintViolation('jti claim is longer than ' . JWTRepository::MAX_JTI_LENGTH . ' bytes');
        }
        $clientId = $claims->get('iss');
        if (!is_string($clientId) || $clientId === '') {
            throw new ConstraintViolation('iss claim is required for JWT');
        }

        // Ask for records still in force now. The token's own exp would not
        // do: a reused token's stored jti_exp equals it, and the lookup's
        // "jti_exp > ?" would then miss the record.
        $existing = $this->jwtRepository->getClientJwtGrantHistory($clientId, $jti, $this->clock->now()->getTimestamp());
        if ($existing !== []) {
            $this->logger->emergency(
                static::class . '->assert() Attempted duplicate usage of JWT token.  This could be a replay attack',
                OAuthLogContext::forJwtAssertion($token, $clientId),
            );
            throw new ConstraintViolation('jti claim has already been used');
        }
    }
}
