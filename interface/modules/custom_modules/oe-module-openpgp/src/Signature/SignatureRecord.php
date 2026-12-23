<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Signature;

final readonly class SignatureRecord
{
    public function __construct(
        public SignatureTargetType $targetType,
        public int $targetId,
        public string $keyFingerprint,
        public string $payloadSha3512,
        public string $armoredSignature,
        public ?string $payload = null,
        public ?int $id = null,
    ) {
    }
}
