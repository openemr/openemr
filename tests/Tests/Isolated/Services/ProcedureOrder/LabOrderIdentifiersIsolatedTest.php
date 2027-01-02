<?php

/**
 * Isolated tests for the placer and filler order numbers one OBR reports.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Services\ProcedureOrder\LabOrderIdentifiers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LabOrderIdentifiersIsolatedTest extends TestCase
{
    /**
     * @return array<string, array{string, string, ?string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function obrFields(): array
    {
        return [
            'both identifiers' => ['4410023', 'FILL-0001', '4410023', 'FILL-0001'],
            'assigning authority is dropped' => ['4410023^LAB', 'FILL-0001^LAB', '4410023', 'FILL-0001'],
            'spaces are trimmed' => [' 4410023 ', ' FILL-0001 ', '4410023', 'FILL-0001'],
            'empty placer and filler' => ['', '', null, null],
            'explicit null placer and filler' => ['""', '""', null, null],
            'explicit null placer with assigning authority' => ['""^LAB', 'FILL-0001', null, 'FILL-0001'],
            'explicit null filler with assigning authority' => ['4410023', '""^LAB', '4410023', null],
            'all-zero placer' => ['0', 'FILL-0001', null, 'FILL-0001'],
            'all-zero placer with padding' => ['0000', 'FILL-0001', null, 'FILL-0001'],
            'a placer with a non-zero character' => ['000A', 'FILL-0001', '000A', 'FILL-0001'],
            'an all-zero filler is still a filler' => ['4410023', '0', '4410023', '0'],
        ];
    }

    #[Test]
    #[DataProvider('obrFields')]
    public function fromObrReadsTheFirstComponent(
        string $obr2,
        string $obr3,
        ?string $placerOrderNumber,
        ?string $fillerOrderNumber,
    ): void {
        $identifiers = LabOrderIdentifiers::fromObr($obr2, $obr3, '^');

        $this->assertSame($placerOrderNumber, $identifiers->placerOrderNumber);
        $this->assertSame($fillerOrderNumber, $identifiers->fillerOrderNumber);
    }

    #[Test]
    public function parsePlacerOrderNumberReadsTheFirstComponent(): void
    {
        $this->assertSame('4410023', LabOrderIdentifiers::parsePlacerOrderNumber(' 4410023 ^LAB', '^'));
        $this->assertNull(LabOrderIdentifiers::parsePlacerOrderNumber('0000', '^'));
        $this->assertNull(LabOrderIdentifiers::parsePlacerOrderNumber('', '^'));
    }

    #[Test]
    public function procedureOrderIdReadsOnlyAPositiveNumericPlacer(): void
    {
        $identifiers = LabOrderIdentifiers::fromObr(' 00123 ^LAB', '', '^');

        $this->assertSame(123, $identifiers->procedureOrderId());
        $this->assertSame(4410023, LabOrderIdentifiers::procedureOrderIdFromPlacer('4410023'));
        $this->assertNull(LabOrderIdentifiers::procedureOrderIdFromPlacer(null));
        $this->assertNull(LabOrderIdentifiers::procedureOrderIdFromPlacer('0000'));
        $this->assertNull(LabOrderIdentifiers::procedureOrderIdFromPlacer('ACC123'));
        $this->assertNull(LabOrderIdentifiers::procedureOrderIdFromPlacer('000A'));
    }

    #[Test]
    public function placeholderPlacerIsNotAnIdentifier(): void
    {
        $this->assertTrue(LabOrderIdentifiers::isPlaceholderPlacer(''));
        $this->assertTrue(LabOrderIdentifiers::isPlaceholderPlacer('0'));
        $this->assertTrue(LabOrderIdentifiers::isPlaceholderPlacer('000'));
        $this->assertFalse(LabOrderIdentifiers::isPlaceholderPlacer('000A'));
        $this->assertFalse(LabOrderIdentifiers::isPlaceholderPlacer('4410023'));
    }
}
