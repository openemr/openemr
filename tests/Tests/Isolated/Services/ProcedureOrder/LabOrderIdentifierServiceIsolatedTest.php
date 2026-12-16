<?php

/**
 * Isolated tests for resolving an OBR's procedure order and validation edge cases.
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
use OpenEMR\Services\ProcedureOrder\LabOrderIdentifiers;
use OpenEMR\Services\ProcedureOrder\LabOrderIdentifierService;
use OpenEMR\Services\ProcedureOrder\LabOrderResolution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/library/translation.inc.php';

class LabOrderIdentifierServiceIsolatedTest extends TestCase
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

    private function resolve(
        int $orderId,
        mixed $cachedRow,
        bool $resultsOnly = false,
        bool $dryRun = false,
        ?string $reportedVisitNumber = '30',
    ): LabOrderResolution {
        return (new LabOrderIdentifierService())->resolveOrderForObr(
            $orderId,
            $cachedRow,
            LabOrderIdentifiers::fromObr('', '', '^'),
            $resultsOnly,
            $dryRun,
            $reportedVisitNumber
        );
    }

    #[Test]
    public function cachedOrderWithMatchingEncounterIsReused(): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => 77, 'control_id' => null];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '77');

        $this->assertNull($resolution->errorMessage);
        $this->assertSame($row, $resolution->orderRow);
        $this->assertFalse($resolution->reloaded);
    }

    #[Test]
    public function cachedOrderWithNumericStringIdIsReused(): void
    {
        $row = ['procedure_order_id' => '42', 'encounter_id' => '77'];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '77');

        $this->assertNull($resolution->errorMessage);
        $this->assertSame($row, $resolution->orderRow);
        $this->assertFalse($resolution->reloaded);
    }

    #[Test]
    public function cachedOrderRejectsDifferentEncounter(): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => 77];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '88');

        $this->assertNull($resolution->orderRow);
        $this->assertSame(
            "Encounter ID '77' for OBR placer order number '42' does not match the PV1 encounter number '88'",
            $resolution->errorMessage
        );
    }

    #[Test]
    public function cachedOrderWithoutLinkedEncounterIsComparedAsZero(): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => 0];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '88');

        $this->assertNull($resolution->orderRow);
        $this->assertSame(
            "Encounter ID '0' for OBR placer order number '42' does not match the PV1 encounter number '88'",
            $resolution->errorMessage
        );
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedEncounterProvider(): array
    {
        return [
            'missing' => [null],
            'non-numeric' => ['not-a-number'],
        ];
    }

    #[Test]
    #[DataProvider('malformedEncounterProvider')]
    public function cachedOrderWithMalformedEncounterIsABadOrderRow(mixed $encounterId): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => $encounterId];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '88');

        $this->assertNull($resolution->orderRow);
        $this->assertSame(
            "Procedure order '42' has an invalid encounter ID",
            $resolution->errorMessage
        );
    }

    #[Test]
    public function cachedOrderWithoutEncounterKeyIsABadOrderRow(): void
    {
        $row = ['procedure_order_id' => 42];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: '88');

        $this->assertNull($resolution->orderRow);
        $this->assertSame(
            "Procedure order '42' has an invalid encounter ID",
            $resolution->errorMessage
        );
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
    public function cachedOrderWithMalformedReportedVisitIsRejected(string $reportedVisitNumber): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => 77];

        $resolution = $this->resolve(42, $row, reportedVisitNumber: $reportedVisitNumber);

        $this->assertNull($resolution->orderRow);
        $this->assertSame(
            "Invalid PV1 encounter number '{$reportedVisitNumber}' for OBR placer order number '42'",
            $resolution->errorMessage
        );
    }

    #[Test]
    public function resultsOnlyOrderSkipsEncounterValidation(): void
    {
        $row = ['procedure_order_id' => 42, 'encounter_id' => null];

        $resolution = $this->resolve(42, $row, resultsOnly: true, dryRun: true, reportedVisitNumber: '88');

        $this->assertNull($resolution->errorMessage);
        $this->assertSame($row, $resolution->orderRow);
        $this->assertFalse($resolution->reloaded);
    }

    #[Test]
    public function dryRunResultsOnlyFeedWithoutOrderYetResolvesToNoRow(): void
    {
        $resolution = $this->resolve(0, false, resultsOnly: true, dryRun: true, reportedVisitNumber: null);

        $this->assertNull($resolution->errorMessage);
        $this->assertNull($resolution->orderRow);
        $this->assertTrue($resolution->reloaded);
    }

    #[Test]
    public function aCachedRowWithZeroOrderIdIsNotReused(): void
    {
        $row = ['procedure_order_id' => 0, 'encounter_id' => 0];

        $resolution = $this->resolve(0, $row, reportedVisitNumber: '88');

        $this->assertNull($resolution->orderRow);
        $this->assertSame('Procedure order not found: 0', $resolution->errorMessage);
        $this->assertFalse($resolution->reloaded);
    }

    /**
     * @return array<string, array{bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingOrderFailureProvider(): array
    {
        return [
            'results-only live' => [true, false],
            'bidirectional dry run' => [false, true],
            'bidirectional live' => [false, false],
        ];
    }

    #[Test]
    #[DataProvider('missingOrderFailureProvider')]
    public function missingOrderFailsUnlessItIsADryRunResultsOnlyFeed(bool $resultsOnly, bool $dryRun): void
    {
        $resolution = $this->resolve(0, false, resultsOnly: $resultsOnly, dryRun: $dryRun, reportedVisitNumber: null);

        $this->assertNull($resolution->orderRow);
        $this->assertSame('Procedure order not found: 0', $resolution->errorMessage);
        $this->assertFalse($resolution->reloaded);
    }
}
