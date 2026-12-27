<?php

/**
 * Clear Insurance Debt on the Collections Report: write off what an invoice
 * still owes, against its own service lines, for the plan payment is awaited
 * from.
 *
 * The amount is the invoice's balance, spread over its service lines that
 * still owe something, in order. A copay or credit not applied to a line
 * lowers the invoice's balance without lowering any line's, so writing off
 * each line's own balance would leave the invoice below zero.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\PaymentProcessing\Recorder;

final class InsuranceDebtWriteOff
{
    public const REASON = 'Adj from collt report';

    /**
     * The write-offs for an invoice, from its InvoiceSummary::arGetInvoiceSummary()
     * lines: one for each service line that owes something, up to the invoice's
     * balance. Lines without a code type (copays, claim-level rows, products)
     * take none.
     *
     * @param array<array-key, mixed> $lines
     * @return list<array{code: string, codeType: string, amount: string}> amounts with 2 decimals
     */
    public static function amounts(array $lines): array
    {
        $remaining = 0;
        foreach ($lines as $line) {
            $remaining += self::cents($line);
        }

        $writeOffs = [];
        foreach ($lines as $code => $line) {
            if ($remaining <= 0) {
                break;
            }
            $codeType = is_array($line) && is_string($line['code_type'] ?? null) ? $line['code_type'] : '';
            $owed = self::cents($line);
            if ($codeType === '' || $owed <= 0) {
                continue;
            }
            $amount = min($owed, $remaining);
            $writeOffs[] = [
                'code' => (string) $code,
                'codeType' => $codeType,
                'amount' => sprintf('%d.%02d', intdiv($amount, 100), $amount % 100),
            ];
            $remaining -= $amount;
        }
        return $writeOffs;
    }

    /**
     * Post the write-offs as adjustments from the plan at $level, under the
     * plan's write-off session for the day, and close the invoice through
     * that level.
     *
     * @param list<array{code: string, codeType: string, amount: string}> $writeOffs
     * @param string $date Y-m-d, the session's check and deposit date
     * @param int $userId users.id of who cleared the debt
     */
    public static function post(int $pid, int $encounter, int $payerId, int $level, array $writeOffs, string $date, int $userId): void
    {
        if ($writeOffs === [] || $payerId <= 0 || $level < 1 || $level > 3) {
            return;
        }
        // Recorder starts a transaction of its own for each line; those join this one.
        QueryUtils::inOuterTransaction(static function () use ($pid, $encounter, $payerId, $level, $writeOffs, $date, $userId): void {
            $sessionId = self::session($payerId, $date, $userId);
            $recorder = new Recorder();
            foreach ($writeOffs as $writeOff) {
                [$code, $modifier] = array_pad(explode(':', $writeOff['code'], 2), 2, '');
                $recorder->recordActivity([
                    'patientId' => (string) $pid,
                    'encounterId' => (string) $encounter,
                    'codeType' => $writeOff['codeType'],
                    'code' => $code,
                    'modifier' => $modifier,
                    'payerType' => (string) $level,
                    'postUser' => (string) $userId,
                    'sessionId' => (string) $sessionId,
                    'payAmount' => '0.00',
                    'adjustmentAmount' => $writeOff['amount'],
                    'memo' => self::REASON,
                ]);
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE form_encounter SET last_level_closed = ? WHERE pid = ? AND encounter = ? AND last_level_closed < ?',
                [$level, $pid, $encounter, $level]
            );
        });
    }

    /**
     * The plan's write-off session for the day, created the first time.
     */
    private static function session(int $payerId, string $date, int $userId): int
    {
        $existing = QueryUtils::fetchSingleValue(
            'SELECT session_id FROM ar_session WHERE payer_id = ? AND reference = ? AND check_date = ? AND deposit_date = ?'
            . ' ORDER BY session_id DESC LIMIT 1',
            'session_id',
            [$payerId, self::REASON, $date, $date]
        );
        if (is_numeric($existing)) {
            return (int) $existing;
        }
        return QueryUtils::sqlInsert(
            'INSERT INTO ar_session (payer_id, user_id, reference, check_date, deposit_date, pay_total) VALUES (?, ?, ?, ?, ?, 0)',
            [$payerId, $userId, self::REASON, $date, $date]
        );
    }

    /**
     * A line's balance in cents; 0 for anything that isn't a number.
     */
    private static function cents(mixed $line): int
    {
        $balance = is_array($line) ? ($line['bal'] ?? null) : null;
        return is_numeric($balance) ? (int) round((float) $balance * 100) : 0;
    }
}
