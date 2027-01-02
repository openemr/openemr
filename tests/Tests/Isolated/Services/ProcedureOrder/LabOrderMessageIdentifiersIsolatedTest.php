<?php

/**
 * Isolated tests for the patient account number a message reports.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Services\ProcedureOrder\LabOrderMessageIdentifiers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LabOrderMessageIdentifiersIsolatedTest extends TestCase
{
    #[Test]
    public function pidAccountWinsWhenPv119ArrivesFirst(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^')
            ->withPid18('ACCOUNT-1', '^');

        $this->assertSame('ACCOUNT-1', $identifiers->patientAccountNumber());
        $this->assertSame('VISIT-1', $identifiers->visitNumber());
    }

    #[Test]
    public function pidAccountWinsWhenItArrivesFirst(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPid18('ACCOUNT-1', '^')
            ->withPv119('VISIT-1', '^');

        $this->assertSame('ACCOUNT-1', $identifiers->patientAccountNumber());
    }

    #[Test]
    public function visitNumberFallsBackForAResultsOnlyFeed(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^');

        $this->assertSame('VISIT-1', $identifiers->patientAccountNumber());
    }

    #[Test]
    public function visitNumberIsNotAnAccountForABidirectionalFeed(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(false)
            ->withPv119('VISIT-1', '^');

        $this->assertNull($identifiers->patientAccountNumber());
        $this->assertSame('VISIT-1', $identifiers->visitNumber());
    }

    #[Test]
    public function anEmptyPid18KeepsTheVisitNumberFallback(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^')
            ->withPid18('', '^');

        $this->assertSame('VISIT-1', $identifiers->patientAccountNumber());
    }

    #[Test]
    public function anEmptyPid18ClearsThePreviousGroupsAccount(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPid18('ACCOUNT-1', '^')
            ->withPid18('', '^');

        $this->assertNull($identifiers->patientAccountNumber());
    }

    #[Test]
    public function anEmptyPv119ClearsThePreviousGroupsVisit(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^')
            ->withPv119('', '^');

        $this->assertNull($identifiers->visitNumber());
        $this->assertNull($identifiers->patientAccountNumber());
    }

    #[Test]
    public function explicitNullPv119BehavesLikeAnEmptyField(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^')
            ->withPv119('""', '^');

        $this->assertNull($identifiers->visitNumber());
        $this->assertNull($identifiers->patientAccountNumber());
    }

    #[Test]
    public function aNewPatientGroupWithoutPv119DoesNotKeepThePreviousVisit(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPid18('', '^')
            ->withPv119('VISIT-A', '^')
            ->withPid18('', '^');

        $this->assertNull($identifiers->visitNumber());
        $this->assertNull($identifiers->patientAccountNumber());
    }

    #[Test]
    public function theLastNonEmptyPid18Wins(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPid18('ACCOUNT-1', '^')
            ->withPid18('ACCOUNT-2', '^');

        $this->assertSame('ACCOUNT-2', $identifiers->patientAccountNumber());
    }

    #[Test]
    public function theLastNonEmptyVisitNumberWins(): void
    {
        $identifiers = LabOrderMessageIdentifiers::forMessage(true)
            ->withPv119('VISIT-1', '^')
            ->withPv119('VISIT-2', '^');

        $this->assertSame('VISIT-2', $identifiers->visitNumber());
    }

    #[Test]
    public function aNewMessageStartsWithNoAccount(): void
    {
        $first = LabOrderMessageIdentifiers::forMessage(true)->withPid18('ACCOUNT-1', '^');
        $second = LabOrderMessageIdentifiers::forMessage(true);

        $this->assertSame('ACCOUNT-1', $first->patientAccountNumber());
        $this->assertNull($second->patientAccountNumber());
        $this->assertNull($second->visitNumber());
    }
}
