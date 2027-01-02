<?php

/**
 * Reads the audit chain on a given connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Doctrine\DBAL\Connection;

final readonly class AuditChainConnectionRows implements AuditChainRows
{
    public function __construct(private Connection $conn)
    {
    }

    public function one(string $sql, array $params): ?array
    {
        $row = $this->conn->fetchAssociative($sql, $params);

        return $row === false ? null : $row;
    }

    public function many(string $sql, array $params): array
    {
        return $this->conn->fetchAllAssociative($sql, $params);
    }
}
