<?php

/**
 * Atomic replacement of an order's answers and dependent order rows.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final class ProcedureOrderAnswerReplacement
{
    /**
     * The legacy row writer joins this transaction, including its per-answer writes.
     *
     * @param Closure(): array<int, int> $writeOrderRows
     * @return array<int, int> Form index to order sequence
     */
    public function save(int $orderId, Closure $writeOrderRows): array
    {
        return QueryUtils::inOuterTransaction(static function () use ($orderId, $writeOrderRows): array {
            // A DELETE with no match can still lock the gap for other orders' inserts.
            $hasAnswers = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT 1 AS has_answers
                FROM procedure_answers
                WHERE procedure_order_id = ?
                LIMIT 1
                SQL,
                'has_answers',
                [$orderId]
            );
            if ($hasAnswers !== null) {
                QueryUtils::sqlStatementThrowException(
                    <<<'SQL'
                    DELETE FROM procedure_answers
                    WHERE procedure_order_id = ?
                    SQL,
                    [$orderId]
                );
            }

            return $writeOrderRows();
        });
    }
}
