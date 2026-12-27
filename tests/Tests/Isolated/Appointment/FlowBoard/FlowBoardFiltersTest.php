<?php

/**
 * Isolated FlowBoardFilters Test
 *
 * How wide the Flow Board's Patient ID box is.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\FlowBoard;

use OpenEMR\Appointment\FlowBoard\FlowBoardFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FlowBoardFiltersTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patientIdProvider(): array
    {
        return [
            'no patients' => ['', 4],
            'short IDs' => ['42', 4],
            'long IDs' => ['1234567', 7],
        ];
    }

    #[DataProvider('patientIdProvider')]
    public function testThePatientIdBoxFitsTheLongestId(string $longestId, int $expected): void
    {
        $this->assertSame($expected, FlowBoardFilters::patientIdLength($longestId));
    }

    public function testTheProviderMenuStartsAtTheUsersOwnProvider(): void
    {
        $this->assertSame('7', FlowBoardFilters::provider(null, '7'));
        $this->assertSame('', FlowBoardFilters::provider(null, ''));
    }

    public function testAPostedProviderWinsEvenWhenItIsAllProviders(): void
    {
        $this->assertSame('', FlowBoardFilters::provider('', '7'));
        $this->assertSame('8', FlowBoardFilters::provider('8', '7'));
    }

    /**
     * @return array<string, array{array<string, ?string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function providerNameProvider(): array
    {
        return [
            'full name' => [['ulname' => 'Lee', 'ufname' => 'Dana', 'umname' => 'J'], 'Lee, Dana J'],
            'no middle name' => [['ulname' => 'Lee', 'ufname' => 'Dana', 'umname' => ''], 'Lee, Dana'],
            'last name only' => [['ulname' => 'Administrator', 'ufname' => '', 'umname' => null], 'Administrator'],
            'no name' => [['ulname' => null, 'ufname' => '', 'umname' => ''], ''],
        ];
    }

    /**
     * @param array<string, ?string> $row
     */
    #[DataProvider('providerNameProvider')]
    public function testARowsProviderNameHasNoTrailingComma(array $row, string $expected): void
    {
        $this->assertSame($expected, FlowBoardFilters::providerName($row));
    }
}
