<?php

/**
 * UniqueID.php
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\JWT\Validation;

use Lcobucci\JWT\Token;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;

class UniqueID implements Constraint
{
    public function __construct(private readonly JWTRepository $jwtRepository)
    {
    }

    /** @throws ConstraintViolation */
    public function assert(Token $token): void
    {
        $jti = $token->claims()->get('jti');
        $exp = $token->claims()->get('exp');
        $iss = $token->claims()->get('iss');

        if (empty($jti)) {
            throw new ConstraintViolation("jti claim is required for JWT");
        }
        // exp can still be absent here: the Validator runs every constraint and
        // collects violations, so PermissiveValidAt's rejection does not stop this one.
        $expCheck = null;
        if ($exp instanceof \DateTimeInterface) {
            $expCheck = $exp->getTimestamp();
        }
        $existingJWT = $this->jwtRepository->getJwtGrantHistoryForJTI($jti, $expCheck);
        if (!empty($existingJWT)) {
            ServiceContainer::getLogger()->emergency(
                static::class . "->assert() Attempted duplicate usage of JWT token.  This could be a replay attack",
                ['clientId' => $iss, 'exp' => $exp, 'jti' => $jti]
            );
            throw new ConstraintViolation("jti claim has already been used");
        }
    }
}
