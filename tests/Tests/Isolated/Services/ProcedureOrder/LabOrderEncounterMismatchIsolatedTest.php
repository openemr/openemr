<?php

/**
 * Isolated tests for checking a bidirectional order against PV1-19.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Services\ProcedureOrder\LabOrderEncounterMismatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LabOrderEncounterMismatchIsolatedTest extends TestCase
{
    #[Test]
    public function missingReportedEncounterIsNotAMismatch(): void
    {
        $this->assertNull(LabOrderEncounterMismatch::between(10, 20, 0));
    }

    #[Test]
    public function matchingEncountersAreNotAMismatch(): void
    {
        $this->assertNull(LabOrderEncounterMismatch::between(10, 20, 20));
    }

    #[Test]
    public function differentEncountersAreAMismatch(): void
    {
        $mismatch = LabOrderEncounterMismatch::between(10, 20, 30);

        $this->assertNotNull($mismatch);
        $this->assertSame(10, $mismatch->orderId);
        $this->assertSame(20, $mismatch->orderEncounterId);
        $this->assertSame(30, $mismatch->reportedEncounterId);
    }

    #[Test]
    public function anOrderWithoutAnEncounterDoesNotMatch(): void
    {
        $mismatch = LabOrderEncounterMismatch::between(10, 0, 30);

        $this->assertNotNull($mismatch);
        $this->assertSame(0, $mismatch->orderEncounterId);
    }
}
