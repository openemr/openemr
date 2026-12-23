<?php

/**
 * Writes openpgp_transfers rows via QueryUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Common\Database\QueryUtils;

final class DbTransferAuditRepository implements TransferAuditRepositoryInterface
{
    public function record(TransferAuditRecord $record): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_transfers`
                (`direction`, `channel`, `pid`, `counterparty_key_fingerprint`,
                 `package_sha3_512`, `manifest`, `user_id`)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $record->direction,
                $record->channel,
                $record->pid,
                $record->counterpartyKeyFingerprint,
                $record->packageSha3_512,
                $record->manifestJson,
                $record->userId,
            ],
        );
    }
}
