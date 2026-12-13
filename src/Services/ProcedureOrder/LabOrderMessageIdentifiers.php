<?php

/**
 * The patient account number a lab reports during one message.
 *
 * PID-18 is the account. A results-only feed sometimes sends the hospital visit
 * number in PV1-19 instead; for a bidirectional feed PV1-19 is our own
 * encounter number, not an account. PID and PV1 may arrive in either order, so
 * each observation is kept separately and resolved when an order is written.
 * Each segment replaces the previous group's value, including with an empty
 * one, so one patient's identifiers cannot reach the next group's order.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Hl7\Hl7Field;

final readonly class LabOrderMessageIdentifiers
{
    private function __construct(
        private ?string $pid18AccountNumber,
        private ?string $pv119VisitNumber,
        private bool $visitNumberIsPatientAccount,
    ) {
    }

    /**
     * Start a new message. A batch can hold several patients, so the account
     * from the previous message must not carry over.
     */
    public static function forMessage(bool $visitNumberIsPatientAccount): self
    {
        return new self(null, null, $visitNumberIsPatientAccount);
    }

    /**
     * PID-18 is the account for the current patient group. An empty value
     * clears the previous group's account; a PV1-19 that arrived earlier in
     * this group stays available as the fallback.
     *
     * @param non-empty-string $componentSeparator
     */
    public function withPid18(string $pid18Field, string $componentSeparator): self
    {
        $accountNumber = Hl7Field::firstComponent($pid18Field, $componentSeparator);

        return new self(
            $accountNumber === '' ? null : $accountNumber,
            $this->pv119VisitNumber,
            $this->visitNumberIsPatientAccount
        );
    }

    /**
     * Each PV1 introduces a patient group with its own visit number, so the
     * last value is the current one. An empty PV1-19 clears the previous
     * group's visit; retaining it would file that patient's account on this
     * group's order. Retaining the first non-empty value would also make a
     * later group's order fail the encounter check.
     *
     * @param non-empty-string $componentSeparator
     */
    public function withPv119(string $pv119Field, string $componentSeparator): self
    {
        $visitNumber = Hl7Field::firstComponent($pv119Field, $componentSeparator);

        return new self(
            $this->pid18AccountNumber,
            $visitNumber === '' ? null : $visitNumber,
            $this->visitNumberIsPatientAccount
        );
    }

    public function visitNumber(): ?string
    {
        return $this->pv119VisitNumber;
    }

    public function patientAccountNumber(): ?string
    {
        if ($this->pid18AccountNumber !== null) {
            return $this->pid18AccountNumber;
        }

        return $this->visitNumberIsPatientAccount ? $this->pv119VisitNumber : null;
    }
}
