<?php

/**
 * Module RuntimeException for all OpenPGP crypto failures.
 *
 * PECL gnupg raises bare \Exception; binary/process failures raise various
 * types. Callers (and core fail-open) only catch RuntimeException|LogicException,
 * so every failure path must throw this (or a subclass).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Exception;

use RuntimeException;
use Throwable;

class OpenPgpCryptoException extends RuntimeException
{
    public static function fromThrowable(Throwable $previous, string $operation): self
    {
        // Never embed secrets or raw PECL messages that might contain material.
        return new self('OpenPGP operation failed: ' . $operation, 0, $previous);
    }
}
