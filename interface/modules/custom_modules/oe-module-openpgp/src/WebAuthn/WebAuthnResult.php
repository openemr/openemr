<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

final readonly class WebAuthnResult
{
    public function __construct(
        public bool $ok,
        public ?WebAuthnFailure $failure = null,
    ) {
    }

    public static function success(): self
    {
        return new self(true);
    }

    public static function fail(WebAuthnFailure $failure): self
    {
        return new self(false, $failure);
    }
}
