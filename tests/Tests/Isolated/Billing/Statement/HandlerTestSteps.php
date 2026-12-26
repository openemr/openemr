<?php

/**
 * Each invoice's encounter owes $owed[encounter] (10.00 when not set).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementAddressException;
use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Billing\Statement\StatementRunSteps;
use OpenEMR\Billing\Statement\StatementVisit;

/**
 * Each invoice's encounter owes $owed[encounter] (10.00 when not set).
 */
final class HandlerTestSteps implements StatementRunSteps
{
    /** @var array<int, float> */
    public array $owed = [];
    /** @var list<int> pids whose email fails */
    public array $emailFailsFor = [];
    public bool $portalAuthorized = true;
    public bool $portalFails = false;
    /** @var list<int> pids whose statement the print rules leave empty */
    public array $emptyFor = [];
    /** @var list<int> pids whose address does not fit the window */
    public array $addressFailsFor = [];
    /** @var list<list<int>> */
    public array $recorded = [];

    public function appendInvoice(array &$stmt, int $pid, int $encounter, string $serviceDate, int $notice): void
    {
        $amount = is_numeric($stmt['amount'] ?? null) ? (float) $stmt['amount'] : 0.0;
        $stmt['amount'] = sprintf('%.2f', $amount + ($this->owed[$encounter] ?? 10.0));
    }

    public function creditEncounters(int $pid, array $excludedEncounterIds): array
    {
        return [];
    }

    public string $mark = '';

    public function buildStatement(array $stmt): string
    {
        $pid = is_numeric($stmt['pid'] ?? null) ? (int) $stmt['pid'] : 0;
        if (in_array($pid, $this->addressFailsFor, true) && ($stmt['screen_copy'] ?? false) !== true) {
            throw new StatementAddressException('The address does not fit the envelope window');
        }
        return in_array($pid, $this->emptyFor, true) ? '' : $this->mark . 'statement ' . $pid . '|';
    }

    public function saveDocument(int $pid, string $statement, bool $screenCopy = false): ?int
    {
        return null;
    }

    public function email(int $pid, string $statement): void
    {
        if (in_array($pid, $this->emailFailsFor, true)) {
            throw new \RuntimeException('Patient email address is invalid');
        }
    }

    public function isPortalAuthorized(int $pid): bool
    {
        return $this->portalAuthorized;
    }

    public function notifyPortal(int $pid, array $invoices, string $statement, string $invoiceId): bool
    {
        return !$this->portalFails;
    }

    public function recordStatement(int $pid, StatementDelivery $delivery, array $visits, ?int $documentId): void
    {
        $this->recorded[] = array_map(static fn(StatementVisit $visit): int => $visit->invoiceId, $visits);
    }
}
