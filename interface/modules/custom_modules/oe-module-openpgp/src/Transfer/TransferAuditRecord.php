<?php

/**
 * Audit row for openpgp_transfers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final readonly class TransferAuditRecord
{
    public function __construct(
        public string $direction,
        public string $channel,
        public int $pid,
        public ?string $counterpartyKeyFingerprint,
        public string $packageSha3_512,
        public string $manifestJson,
        public int $userId,
    ) {
        if (!in_array($direction, ['export', 'import'], true)) {
            throw new \InvalidArgumentException('Invalid transfer direction');
        }
        if (!in_array($channel, ['usb', 'email'], true)) {
            throw new \InvalidArgumentException('Invalid transfer channel');
        }
    }
}
