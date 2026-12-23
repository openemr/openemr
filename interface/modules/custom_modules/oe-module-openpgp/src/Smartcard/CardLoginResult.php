<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

final readonly class CardLoginResult
{
    public function __construct(
        public bool $ok,
        public ?CardLoginFailure $failure = null,
        public ?string $fingerprint = null,
    ) {
    }

    public static function success(string $fingerprint): self
    {
        return new self(true, null, $fingerprint);
    }

    public static function fail(CardLoginFailure $failure): self
    {
        return new self(false, $failure, null);
    }
}
