<?php

/**
 * Records what the run asked for; "lines" are the encounters added and the amount is their sum.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Billing\Statement\StatementRunSteps;
use OpenEMR\Billing\Statement\StatementVisit;

/**
 * Records what the run asked for; "lines" are the encounters added and the amount is their sum.
 */
final class FakeStatementRunSteps implements StatementRunSteps
{
    /** @var array<int, float> encounter => balance */
    public array $owed = [];
    /** @var array<int, list<array{encounter: int, date: string, stmt_count: int}>> */
    public array $credits = [];
    /** @var list<int> pids whose statement comes out empty */
    public array $emptyFor = [];
    /** @var array<int, string> pid => email error */
    public array $emailFailsFor = [];
    /** @var array<int, bool> */
    public array $portalAuthorized = [];
    public bool $portalFails = false;

    /** @var list<array<string, mixed>> */
    public array $built = [];
    /** @var list<array{int, list<int>}> */
    public array $creditLookups = [];
    /** @var list<array{int, string}> */
    public array $saved = [];
    /** @var list<array{int, string}> */
    public array $emailed = [];
    /** @var list<array{int, int, string, string}> pid, invoices sent, statement, invoice id */
    public array $portal = [];
    /** @var list<list<int>> form_encounter.id of the invoices each recorded statement counted */
    public array $recorded = [];
    /** @var list<array{int, string, list<array{int, int, string}>, ?int}> pid, delivery, visits, document id */
    public array $logged = [];
    private int $nextDocumentId = 500;
    public bool $saveFails = false;
    /** @var list<int> */
    public array $addressFailsFor = [];
    /** @var list<bool> */
    public array $screenCopies = [];

    public function appendInvoice(array &$stmt, int $pid, int $encounter, string $serviceDate, int $notice): void
    {
        $encounters = is_array($stmt['encounters'] ?? null) ? $stmt['encounters'] : [];
        $encounters[] = $encounter;
        $stmt['encounters'] = $encounters;
        $amount = is_numeric($stmt['amount'] ?? null) ? (float) $stmt['amount'] : 0.0;
        $stmt['amount'] = sprintf('%.2f', $amount + ($this->owed[$encounter] ?? 0.0));
    }

    public function creditEncounters(int $pid, array $excludedEncounterIds): array
    {
        $this->creditLookups[] = [$pid, $excludedEncounterIds];
        return $this->credits[$pid] ?? [];
    }

    public function buildStatement(array $stmt): string
    {
        $this->built[] = $stmt;
        $pid = is_numeric($stmt['pid'] ?? null) ? (int) $stmt['pid'] : 0;
        if (in_array($pid, $this->addressFailsFor, true) && ($stmt['screen_copy'] ?? false) !== true) {
            throw new \OpenEMR\Billing\Statement\StatementAddressException('The address does not fit the envelope window');
        }
        return in_array($pid, $this->emptyFor, true) ? '' : 'statement ' . $pid . '|';
    }

    public function saveDocument(int $pid, string $statement, bool $screenCopy = false): int
    {
        if ($this->saveFails) {
            throw new \RuntimeException('cache directory not writable');
        }
        $this->saved[] = [$pid, $statement];
        $this->screenCopies[] = $screenCopy;
        return $this->nextDocumentId++;
    }

    public function email(int $pid, string $statement): void
    {
        $this->emailed[] = [$pid, $statement];
        if (isset($this->emailFailsFor[$pid])) {
            throw new \RuntimeException($this->emailFailsFor[$pid]);
        }
    }

    public function isPortalAuthorized(int $pid): bool
    {
        return $this->portalAuthorized[$pid] ?? true;
    }

    public function notifyPortal(int $pid, array $invoices, string $statement, string $invoiceId): bool
    {
        $this->portal[] = [$pid, count($invoices), $statement, $invoiceId];
        return !$this->portalFails;
    }

    public function recordStatement(int $pid, StatementDelivery $delivery, array $visits, ?int $documentId): void
    {
        $this->recorded[] = array_map(static fn(StatementVisit $visit): int => $visit->invoiceId, $visits);
        $this->logged[] = [
            $pid,
            $delivery->name,
            array_map(static fn(StatementVisit $visit): array => [$visit->invoiceId, $visit->encounter, $visit->amount], $visits),
            $documentId,
        ];
    }
}
