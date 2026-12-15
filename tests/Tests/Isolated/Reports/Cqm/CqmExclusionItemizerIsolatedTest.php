<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Reports\Cqm;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Reports\Cqm\CqmExclusionItemizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class CqmExclusionItemizerIsolatedTest extends TestCase
{
    /** @var list<array{int, int, int, int, string}> */
    private array $written = [];

    private function itemizer(): CqmExclusionItemizer
    {
        return new CqmExclusionItemizer(
            7,
            3,
            function (int $reportId, int $itemizedTestId, int $pass, int $patientId, string $title): void {
                $this->written[] = [$reportId, $itemizedTestId, $pass, $patientId, $title];
            },
        );
    }

    public function testFromGlobalsReturnsNullWhenNotItemizing(): void
    {
        $this->assertNull(CqmExclusionItemizer::fromGlobals(new OEGlobalsBag([])));
        $this->assertNull(CqmExclusionItemizer::fromGlobals(new OEGlobalsBag(['report_itemizing_temp_flag_and_id' => 0])));
    }

    public function testFromGlobalsReturnsItemizerWhenItemizing(): void
    {
        $globals = new OEGlobalsBag([
            'report_itemizing_temp_flag_and_id' => 7,
            'report_itemized_test_id_iterator' => 3,
        ]);

        $this->assertInstanceOf(CqmExclusionItemizer::class, CqmExclusionItemizer::fromGlobals($globals));
    }

    public function testRecordWritesExcludedThenExceptionPatients(): void
    {
        $this->itemizer()->record('Numerator 1', ['12', 34], ['56']);

        $this->assertSame([
            [7, 3, CqmExclusionItemizer::PASS_EXCLUDED, 12, 'Numerator 1'],
            [7, 3, CqmExclusionItemizer::PASS_EXCLUDED, 34, 'Numerator 1'],
            [7, 3, CqmExclusionItemizer::PASS_EXCEPTION, 56, 'Numerator 1'],
        ], $this->written);
    }

    public function testRecordRejectsNonStringTitle(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->itemizer()->record(1, ['12'], []);
    }

    #[DataProvider('invalidPatientIdProvider')]
    public function testRecordRejectsInvalidPatientIdBeforeWriting(mixed $patientId): void
    {
        try {
            $this->itemizer()->record('Numerator', ['12'], [$patientId]);
            $this->fail('Expected UnexpectedValueException');
        } catch (\UnexpectedValueException) {
            $this->assertSame([], $this->written);
        }
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidPatientIdProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'empty string' => [''],
            'non-numeric' => ['abc'],
            'null' => [null],
        ];
    }
}
