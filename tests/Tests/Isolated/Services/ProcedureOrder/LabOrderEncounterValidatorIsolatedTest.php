<?php

/**
 * Isolated tests for validating an order's stored encounter against PV1-19.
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
use OpenEMR\Services\ProcedureOrder\LabOrderEncounterValidator;
use OpenEMR\Services\ProcedureOrder\LabOrderId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/library/translation.inc.php';

class LabOrderEncounterValidatorIsolatedTest extends TestCase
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

    private function validate(mixed $storedEncounterId, ?string $reportedVisitNumber): ?string
    {
        return (new LabOrderEncounterValidator())->validate(
            new LabOrderId(42),
            $storedEncounterId,
            $reportedVisitNumber
        );
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function matchingStoredEncounterProvider(): array
    {
        return [
            'positive int' => [20],
            'numeric string' => ['20'],
            'zero-padded numeric string' => ['0020'],
        ];
    }

    #[Test]
    #[DataProvider('matchingStoredEncounterProvider')]
    public function matchingEncountersAreAccepted(mixed $storedEncounterId): void
    {
        $this->assertNull($this->validate($storedEncounterId, '20'));
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unlinkedOrderEncounterProvider(): array
    {
        return [
            'int zero' => [0],
            'string zero' => ['0'],
            'zero-padded string zero' => ['000'],
        ];
    }

    #[Test]
    #[DataProvider('unlinkedOrderEncounterProvider')]
    public function anUnlinkedOrderIsComparedAsEncounterZero(mixed $storedEncounterId): void
    {
        $this->assertSame(
            "Encounter ID '0' for OBR placer order number '42' does not match the PV1 encounter number '30'",
            $this->validate($storedEncounterId, '30')
        );
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidStoredEncounterProvider(): array
    {
        return [
            'missing' => [null],
            'empty string' => [''],
            'non-numeric string' => ['not-a-number'],
            'numeric prefix with suffix' => ['12a'],
            'negative int' => [-5],
            'negative string' => ['-5'],
            'float' => [12.5],
        ];
    }

    #[Test]
    #[DataProvider('invalidStoredEncounterProvider')]
    public function aMissingOrNonNumericStoredEncounterIsABadOrderRow(mixed $storedEncounterId): void
    {
        $this->assertSame(
            "Procedure order '42' has an invalid encounter ID",
            $this->validate($storedEncounterId, '30')
        );
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function uncheckedReportedVisitProvider(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'zero' => ['0'],
            'zero padded' => ['000'],
        ];
    }

    #[Test]
    #[DataProvider('uncheckedReportedVisitProvider')]
    public function aReportedVisitNumberIsNotCheckedWhenItIsMissingEmptyOrZero(?string $reportedVisitNumber): void
    {
        $this->assertNull($this->validate(20, $reportedVisitNumber));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedReportedVisitProvider(): array
    {
        return [
            'numeric prefix with suffix' => ['30ABC'],
            'leading plus' => ['+30'],
            'decimal' => ['30.0'],
            'negative' => ['-30'],
            'non-numeric' => ['not-a-number'],
        ];
    }

    #[Test]
    #[DataProvider('malformedReportedVisitProvider')]
    public function aMalformedReportedVisitNumberIsAnExplicitError(string $reportedVisitNumber): void
    {
        $this->assertSame(
            "Invalid PV1 encounter number '{$reportedVisitNumber}' for OBR placer order number '42'",
            $this->validate(20, $reportedVisitNumber)
        );
    }

    #[Test]
    public function differentEncountersAreReportedWithTheExpectedWording(): void
    {
        $this->assertSame(
            "Encounter ID '20' for OBR placer order number '42' does not match the PV1 encounter number '30'",
            $this->validate(20, '30')
        );
    }
}
