<?php

/**
 * A patient statement run: the checked invoices, one statement per patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

use OpenEMR\Billing\StatementEnvelope;
use Psr\Log\LoggerInterface;

/**
 * Takes the checked invoices (StatementInvoices::forRun(), ordered so each
 * patient's invoices are together) and builds one statement per patient:
 * every invoice's lines, then the patient's credits on other encounters so the
 * amount due nets them. A Due Pt run sends nothing to a patient left with
 * nothing due, and no run sends a statement the site's print rules leave
 * empty (a total at or under the minimum amount to print); those are logged
 * and listed in the result. Statements go to the portal, by email, or into one
 * batch to print or download, each also saved to the patient's documents; an
 * email that can't be sent is listed in the result and the statement goes
 * nowhere. Invoices are counted as statemented, and logged one row per
 * invoice in the statement log, only for statements that went out, and only
 * when the run records (not Without Update).
 */
final readonly class StatementRun
{
    public function __construct(private StatementRunSteps $steps, private LoggerInterface $logger)
    {
    }

    /**
     * @param list<array<string, mixed>> $invoices
     * @param bool $recordRun count the invoices as statemented (not Without Update)
     * @param bool $skipNothingDue send nothing to a patient whose credits leave nothing due (Due Pt)
     * @param string $today Y-m-d
     */
    public function run(
        array $invoices,
        StatementDelivery $delivery,
        bool $recordRun,
        bool $skipNothingDue,
        string $today,
    ): StatementRunResult {
        $checkedIds = [];
        foreach ($invoices as $invoice) {
            $checkedIds[] = self::int($invoice, 'id');
        }

        $output = '';
        $written = 0;
        $skipped = [];
        $belowMinimum = [];
        $emailFailures = [];
        $skippedAddress = [];

        foreach (self::byPatient($invoices) as $pid => $patientInvoices) {
            [$stmt, $visits, $snapshots] = $this->buildPatientStatement(
                $pid,
                $patientInvoices,
                $checkedIds,
                $today,
                $delivery === StatementDelivery::Portal
            );
            $patient = is_string($stmt['patient'] ?? null) ? $stmt['patient'] : '';
            $toRecord = $recordRun ? $visits : [];

            if ($delivery === StatementDelivery::Portal) {
                if (!$this->steps->isPortalAuthorized($pid)) {
                    return $this->result($output, $written, $skipped, $belowMinimum, $emailFailures, $skippedAddress, StatementRunResult::PORTAL_NOT_AUTHORIZED, $invoices);
                }
                $stmt['screen_copy'] = true;
                try {
                    $statement = $this->steps->buildStatement($stmt);
                } catch (StatementAddressException) {
                    $skippedAddress[] = $patient;
                    $this->logger->warning('Statement not sent: the address does not fit the envelope window', [
                        'pid' => $pid,
                        'encounters' => array_map(static fn(StatementVisit $visit): int => $visit->encounter, $visits),
                        'delivery' => $delivery->name,
                    ]);
                    continue;
                }
                $invoiceId = $pid . '-' . self::string($stmt, 'encounter');
                if (!$this->steps->notifyPortal($pid, $snapshots, $statement, $invoiceId)) {
                    return $this->result($output, $written, $skipped, $belowMinimum, $emailFailures, $skippedAddress, StatementRunResult::PORTAL_FAILED, $invoices);
                }
                // Count the invoices as statemented only once the portal has the statement.
                if ($toRecord !== []) {
                    $this->steps->recordStatement($pid, $delivery, $toRecord, null);
                }
                continue;
            }

            $amountDue = is_numeric($stmt['amount'] ?? null) ? (float) $stmt['amount'] : 0.0;
            if ($skipNothingDue && $amountDue <= 0) {
                // Nothing is due once the credits are netted, so no statement goes
                // out and the invoices aren't counted as statemented.
                $skipped[] = $patient;
                continue;
            }

            if ($delivery === StatementDelivery::Email) {
                // An email is read on screen. The statement uses the stock layout.
                $stmt['screen_copy'] = true;
            }
            try {
                $statement = $this->steps->buildStatement($stmt);
            } catch (StatementAddressException) {
                $skippedAddress[] = $patient;
                $this->logger->warning('Statement not sent: the address does not fit the envelope window', [
                    'pid' => $pid,
                    'encounters' => array_map(static fn(StatementVisit $visit): int => $visit->encounter, $visits),
                    'delivery' => $delivery->name,
                ]);
                continue;
            }
            if ($statement === '') {
                // The site's print rules leave this statement out (its total is at or
                // under the minimum amount to print). Nothing goes in the batch or the
                // patient's documents, and the invoices aren't counted as statemented.
                $belowMinimum[] = $patient;
                $this->logger->warning('Statement not sent: the print rules leave it empty', [
                    'pid' => $pid,
                    'encounters' => array_map(static fn(StatementVisit $visit): int => $visit->encounter, $visits),
                    'amount' => $amountDue,
                    'delivery' => $delivery->name,
                ]);
                continue;
            }
            $visible = StatementEnvelope::stripTextBatchMarks($statement);
            if ($delivery === StatementDelivery::Email) {
                try {
                    $this->steps->email($pid, $visible);
                } catch (\RuntimeException | \InvalidArgumentException $e) {
                    // Nothing went out: the statement isn't saved and its invoices aren't counted.
                    // StatementEmail's messages are written for the biller.
                    $emailFailures[] = $patient . ': ' . $e->getMessage();
                    continue;
                }
            }
            $output .= $statement;
            $written++;
            try {
                $documentId = $this->steps->saveDocument(
                    $pid,
                    $visible,
                    $delivery === StatementDelivery::Email
                );
            } catch (\Throwable $e) {
                // An emailed statement already went out: count and log it without a
                // document before the failure stops the run. A printed or downloaded
                // one never does, as the failure stops the batch too.
                if ($toRecord !== [] && $delivery === StatementDelivery::Email) {
                    $this->steps->recordStatement($pid, $delivery, $toRecord, null);
                }
                throw $e;
            }
            if ($toRecord !== []) {
                $this->steps->recordStatement($pid, $delivery, $toRecord, $documentId);
            }
        }

        return $this->result($output, $written, $skipped, $belowMinimum, $emailFailures, $skippedAddress, null, $invoices);
    }

    /**
     * One patient's statement: header from the first invoice, every invoice's
     * lines, then the credits on the patient's other encounters.
     *
     * @param non-empty-list<array<string, mixed>> $invoices
     * @param list<int> $checkedIds
     * @return array{array<string, mixed>, list<StatementVisit>, list<array<string, mixed>>} the
     *     statement, the invoices it covers with the balance each adds and, for the portal, the statement
     *     after each invoice
     */
    private function buildPatientStatement(int $pid, array $invoices, array $checkedIds, string $today, bool $keepSnapshots): array
    {
        $stmt = [];
        $visits = [];
        $snapshots = [];
        $last = count($invoices) - 1;
        foreach ($invoices as $i => $invoice) {
            $serviceDate = substr(self::string($invoice, 'date'), 0, 10);
            if ($i === 0) {
                $stmt = [
                    'fid' => $invoice['id'] ?? null,
                    'cid' => $invoice['pid'] ?? null,
                    'pid' => $invoice['pid'] ?? null,
                    'dun_count' => $invoice['stmt_count'] ?? null,
                    'bill_note' => $invoice['pat_billing_note'] ?? null,
                    'enc_bill_note' => $invoice['enc_billing_note'] ?? null,
                    'bill_level' => $invoice['last_level_billed'] ?? null,
                    'level_closed' => $invoice['last_level_closed'] ?? null,
                    'patient' => self::string($invoice, 'fname') . ' ' . self::string($invoice, 'lname'),
                    'encounter' => $invoice['encounter'] ?? null,
                    'provider_id' => $invoice['provider_id'] ?? null,
                    // To the guardian (guarantor) in the patient's demographics when there is one,
                    // at their address when it is filled in; otherwise to the patient.
                    'to' => StatementRecipient::lines($invoice),
                    'lines' => [],
                    'amount' => '0.00',
                    'ins_paid' => 0,
                    'today' => $today,
                    'duedate' => $serviceDate,
                ];
            } elseif ($serviceDate < self::string($stmt, 'duedate')) {
                // Report the oldest due date.
                $stmt['duedate'] = $serviceDate;
            }
            $stmt['age'] = round((strtotime($today) - strtotime(self::string($stmt, 'duedate'))) / (24 * 60 * 60));

            $before = self::amount($stmt);
            $this->steps->appendInvoice($stmt, $pid, self::int($invoice, 'encounter'), $serviceDate, self::int($invoice, 'stmt_count') + 1);
            $visits[] = new StatementVisit(
                self::int($invoice, 'id'),
                self::int($invoice, 'encounter'),
                sprintf('%.2f', self::amount($stmt) - $before)
            );

            if ($i === $last) {
                // The patient's other encounters that hold a credit (overpaid, never
                // listed as due, so never checked) go on as their own dated lines, so
                // the amount due nets them instead of billing the open encounters in
                // full. Their statement counts are left alone.
                foreach ($this->steps->creditEncounters($pid, $checkedIds) as $credit) {
                    $this->steps->appendInvoice($stmt, $pid, $credit['encounter'], substr($credit['date'], 0, 10), $credit['stmt_count'] + 1);
                }
            }
            if ($keepSnapshots) {
                $snapshots[] = $stmt;
            }
        }
        return [$stmt, $visits, $snapshots];
    }

    /**
     * The invoices grouped by patient, in the order they came (each patient's
     * invoices are together in StatementInvoices::forRun()).
     *
     * @param list<array<string, mixed>> $invoices
     * @return array<int, non-empty-list<array<string, mixed>>>
     */
    private static function byPatient(array $invoices): array
    {
        $groups = [];
        foreach ($invoices as $invoice) {
            $groups[self::int($invoice, 'pid')][] = $invoice;
        }
        return $groups;
    }

    /**
     * @param list<string> $skipped
     * @param list<string> $belowMinimum
     * @param list<string> $emailFailures
     * @param list<string> $skippedAddress
     * @param list<array<string, mixed>> $invoices
     */
    private function result(string $output, int $written, array $skipped, array $belowMinimum, array $emailFailures, array $skippedAddress, ?string $portalError, array $invoices): StatementRunResult
    {
        $pids = array_unique(array_map(static fn(array $invoice): int => self::int($invoice, 'pid'), $invoices));
        $onlyPatient = null;
        if (count($pids) === 1 && $invoices !== []) {
            $onlyPatient = ['firstName' => self::string($invoices[0], 'fname'), 'pid' => self::int($invoices[0], 'pid')];
        }
        return new StatementRunResult($output, $written, $skipped, $belowMinimum, $emailFailures, $skippedAddress, $portalError, $onlyPatient);
    }

    /**
     * The statement's amount due so far.
     *
     * @param array<string, mixed> $stmt
     */
    private static function amount(array $stmt): float
    {
        return is_numeric($stmt['amount'] ?? null) ? (float) $stmt['amount'] : 0.0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function int(array $row, string $key): int
    {
        return is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }
}
