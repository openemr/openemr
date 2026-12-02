<?php

/**
 * UniqueID.php
 *
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\JWT\Validation;

use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;
use OpenEMR\Common\Auth\OpenIDConnect\Logging\OAuthLogContext;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class UniqueID implements Constraint
{
    /**
     * @param string $clientId The authenticating client. JTIs are unique per
     *        client, so the replay lookup is scoped to it.
     */
    public function __construct(
        private readonly JWTRepository $jwtRepository,
        private readonly ClockInterface $clock,
        private readonly string $clientId,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @throws ConstraintViolation */
    public function assert(Token $token): void
    {
        if (!$token instanceof Plain) {
            throw new ConstraintViolation('jti check requires an unencrypted JWT');
        }
        $jti = $token->claims()->get('jti');

        if (!is_string($jti) || $jti === '') {
            throw new ConstraintViolation("jti claim is required for JWT");
        }
        if (strlen($jti) > JWTRepository::MAX_JTI_LENGTH) {
            throw new ConstraintViolation('jti claim is longer than ' . JWTRepository::MAX_JTI_LENGTH . ' bytes');
        }

        // Look up by current clock time, NOT the token's own exp. The repo
        // filter is `jti_exp > FROM_UNIXTIME(?)` and the stored value equals
        // the token's exp, so passing the token's exp here makes the strict
        // `>` comparison false on a replay (stored == supplied) and the
        // existing row is missed. Passing now() instead asks "is there any
        // record for this jti whose validity window is still open."
        $nowTimestamp = $this->clock->now()->getTimestamp();
        $existingJWT = $this->jwtRepository->getClientJwtGrantHistory($this->clientId, $jti, $nowTimestamp);
        if ($existingJWT !== []) {
            $this->logger->emergency(
                static::class . "->assert() Attempted duplicate usage of JWT token.  This could be a replay attack",
                OAuthLogContext::forJwtAssertion($token, $this->clientId),
            );
            throw new ConstraintViolation("jti claim has already been used");
        }
    }
}
