<?php

/**
 * Scripted rows for audit chain reader tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\AuditChainRows;

/**
 * Returns the first scripted row whose SQL fragment is in the query.
 */
final readonly class ScriptedChainRows implements AuditChainRows
{
    /**
     * @param array<string, array<string, mixed>|null> $ones
     * @param array<string, list<array<string, mixed>>> $manys
     * @param array<string, mixed>|null $fallbackAnchor
     */
    public function __construct(
        private array $ones,
        private array $manys,
        private ?array $fallbackAnchor = null,
    ) {
    }

    public function one(string $sql, array $params): ?array
    {
        foreach ($this->ordered(array_keys($this->ones)) as $needle) {
            if (str_contains($sql, $needle)) {
                return $this->ones[$needle];
            }
        }

        return str_contains($sql, 'log_chain_anchor') ? $this->fallbackAnchor : null;
    }

    public function many(string $sql, array $params): array
    {
        foreach ($this->ordered(array_keys($this->manys)) as $needle) {
            if (str_contains($sql, $needle)) {
                return $this->manys[$needle];
            }
        }

        return [];
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function ordered(array $needles): array
    {
        usort($needles, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return $needles;
    }
}
