<?php

/**
 * Detached-signature verification failure with a typed reason.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Exception;

enum VerificationFailureReason
{
    case UnknownKey;
    case RevokedKey;
    case ExpiredKey;
    case BadSignature;
}

final class OpenPgpVerificationException extends OpenPgpCryptoException
{
    public function __construct(
        public readonly VerificationFailureReason $reason,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : 'OpenPGP verification failed: ' . $reason->name);
    }
}
