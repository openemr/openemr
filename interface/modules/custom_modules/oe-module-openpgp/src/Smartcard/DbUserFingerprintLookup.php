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

use OpenEMR\Common\Database\QueryUtils;

final class DbUserFingerprintLookup implements UserFingerprintLookupInterface
{
    public function fingerprintsForUser(int $userId): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `fingerprint` FROM `openpgp_keys`
             WHERE `user_id` = ? AND `revoked_at` IS NULL',
            [$userId],
        );
        $out = [];
        foreach ($rows as $row) {
            $fp = $row['fingerprint'] ?? null;
            if (is_string($fp) && $fp !== '') {
                $out[] = strtoupper($fp);
            }
        }
        return $out;
    }
}
