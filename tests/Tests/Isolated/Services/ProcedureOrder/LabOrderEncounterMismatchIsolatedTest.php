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

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ProcedureOrder\EncounterId;
use OpenEMR\Services\ProcedureOrder\LabOrderEncounterMismatch;
use OpenEMR\Services\ProcedureOrder\LabOrderId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/library/translation.inc.php';

class LabOrderEncounterMismatchIsolatedTest extends TestCase
{
    private bool $hadDisableTranslation = false;
    private bool $disableTranslation = false;

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->hadDisableTranslation = $globals->has('disable_translation');
        $this->disableTranslation = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadDisableTranslation) {
            $globals->set('disable_translation', $this->disableTranslation);
            return;
        }
        $globals->remove('disable_translation');
        unset($GLOBALS['disable_translation']);
    }

    #[Test]
    public function missingReportedEncounterIsNotAMismatch(): void
    {
        $this->assertNull(LabOrderEncounterMismatch::between(
            new LabOrderId(10),
            new EncounterId(20),
            null
        ));
    }

    #[Test]
    public function matchingEncountersAreNotAMismatch(): void
    {
        $this->assertNull(LabOrderEncounterMismatch::between(
            new LabOrderId(10),
            new EncounterId(20),
            new EncounterId(20)
        ));
    }

    #[Test]
    public function differentEncountersAreAMismatch(): void
    {
        $mismatch = LabOrderEncounterMismatch::between(
            new LabOrderId(10),
            new EncounterId(20),
            new EncounterId(30)
        );

        $this->assertNotNull($mismatch);
        $this->assertSame(10, $mismatch->orderId->value);
        $this->assertSame(20, $mismatch->orderEncounterId?->value);
        $this->assertSame(30, $mismatch->reportedEncounterId->value);
        $this->assertSame(
            "Encounter ID '20' for OBR placer order number '10' does not match the PV1 encounter number '30'",
            $mismatch->message()
        );
    }

    #[Test]
    public function anOrderWithoutAnEncounterDoesNotMatch(): void
    {
        $mismatch = LabOrderEncounterMismatch::between(
            new LabOrderId(10),
            null,
            new EncounterId(30)
        );

        $this->assertNotNull($mismatch);
        $this->assertNull($mismatch->orderEncounterId);
        $this->assertSame(
            "Encounter ID '0' for OBR placer order number '10' does not match the PV1 encounter number '30'",
            $mismatch->message()
        );
    }

    #[Test]
    public function anOrderIdMustBePositive(): void
    {
        $this->expectException(\DomainException::class);
        new LabOrderId(0);
    }

    #[Test]
    public function anEncounterIdMustBePositive(): void
    {
        $this->expectException(\DomainException::class);
        new EncounterId(0);
    }
}
