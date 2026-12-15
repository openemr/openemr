<?php

/**
 * The queries the tamper report uses to walk the audit chain.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

/**
 * One row, or none, and a list of rows. The reader does not open the database itself.
 */
interface AuditChainRows
{
    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params): ?array;

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function many(string $sql, array $params): array;
}
