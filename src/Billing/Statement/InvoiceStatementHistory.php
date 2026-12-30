<?php

/**
 * Statements Sent on the invoice page, with the statements the visit has
 * been on.
 *
 * The count can be lower than the log: sending an encounter back for
 * rebilling (deleting its billing, or reopening it for a policy added
 * later) puts the count back to 0 and keeps the log. It can't rightly be
 * higher. A higher count is a statement run counted twice or a count raised
 * by hand, or statements sent before the log existed (#16037).
 *
 * The log starts empty on upgrade, so a visit with no logged statements is
 * one whose statements all predate it, and isn't flagged: otherwise every
 * older invoice would carry the warning.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

final readonly class InvoiceStatementHistory
{
    /**
     * @param int $statementCount form_encounter.stmt_count
     * @param list<StatementLogEntry> $entries
     */
    public function __construct(
        public int $statementCount,
        public array $entries,
    ) {
    }

    public static function forVisit(int $pid, int $encounter, int $statementCount): self
    {
        return new self($statementCount, StatementLog::forVisit($pid, $encounter));
    }

    /**
     * True when the visit has logged statements and the count is above
     * their number.
     */
    public function countAboveLog(): bool
    {
        return $this->entries !== [] && $this->statementCount > count($this->entries);
    }
}
