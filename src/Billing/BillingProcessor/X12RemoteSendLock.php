<?php

/**
 * The lock a send holds on a claim file's tracker row while it uploads the file.
 *
 * A row in progress belongs to the send that holds its lock. Marking the row
 * as resolved needs the same lock, so it cannot happen between a send taking
 * the file and recording the outcome. The lock is a database lock held by the
 * connection: a send that is interrupted loses it when its connection ends,
 * which is what leaves an in-progress row free to be resolved.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\BillingProcessor;

use OpenEMR\Common\Database\QueryUtils;

final readonly class X12RemoteSendLock
{
    /**
     * Lock names are shared by every database on the server, so the name
     * carries the database as well as the row. A lock name can be 64
     * characters: this is 61 for the largest row id.
     */
    private const NAME_SQL = "CONCAT('x12_send_', ?, '_', MD5(DATABASE()))";

    /**
     * The name of the lock for a tracker row.
     */
    public function name(int $trackerId): string
    {
        $name = QueryUtils::fetchSingleValue('SELECT ' . self::NAME_SQL . ' AS `name`', 'name', [$trackerId]);
        if (!is_string($name)) {
            throw new \RuntimeException('Could not name the send lock of a claim file');
        }
        return $name;
    }

    /**
     * Take the lock without waiting.
     *
     * @return bool false when another connection holds it
     */
    public function acquire(int $trackerId): bool
    {
        $got = QueryUtils::fetchSingleValue('SELECT GET_LOCK(' . self::NAME_SQL . ', 0) AS `got`', 'got', [$trackerId]);
        return $got === 1 || $got === '1';
    }

    public function release(int $trackerId): void
    {
        QueryUtils::fetchSingleValue('SELECT RELEASE_LOCK(' . self::NAME_SQL . ') AS `released`', 'released', [$trackerId]);
    }
}
