<?php

/**
 * Looks up verified openpgp_keys linked to users.email (staff or address-book).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Transfer\TransferRecipient;

final class DbVerifiedRecipientResolver implements VerifiedRecipientResolverInterface
{
    public function findVerifiedByEmail(string $email): ?TransferRecipient
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT k.`fingerprint`, k.`armored_public_key`
             FROM `openpgp_keys` k
             INNER JOIN `users` u ON u.`id` = k.`user_id`
             WHERE LOWER(u.`email`) = LOWER(?)
               AND k.`revoked_at` IS NULL
               AND k.`verified_at` IS NOT NULL
             ORDER BY k.`id` ASC
             LIMIT 1',
            [$email],
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        $fp = $row['fingerprint'] ?? null;
        $pub = $row['armored_public_key'] ?? null;
        if (!is_string($fp) || !is_string($pub) || $fp === '' || $pub === '') {
            return null;
        }
        return new TransferRecipient(strtoupper($fp), $pub, true);
    }
}
