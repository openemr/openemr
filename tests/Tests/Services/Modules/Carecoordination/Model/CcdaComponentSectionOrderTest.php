<?php

/**
 * Database tests for the order of the C-CDA component and section list on the setup and mapper screens.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Carecoordination\Model;

use Carecoordination\Model\MapperTable;
use Carecoordination\Model\SetupTable;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CcdaComponentSectionOrderTest extends TestCase
{
    /**
     * @return array<string, array{SetupTable|MapperTable}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tableProvider(): array
    {
        return [
            'setup screen' => [new SetupTable()],
            'mapper screen' => [new MapperTable()],
        ];
    }

    /**
     * Components without sections come first, then components with sections;
     * each group in component ID order, and sections in section ID order.
     */
    #[DataProvider('tableProvider')]
    public function testComponentsAndSectionsComeBackInIdOrder(SetupTable|MapperTable $table): void
    {
        $actual = [];
        foreach ($table->getSections() as $row) {
            $actual[] = [
                self::stringValue($row['ccda_components_field']),
                self::nullableStringValue($row['ccda_sections_field']),
            ];
        }

        self::assertSame(self::expectedOrder(), $actual);
    }

    /**
     * Build the expected [component field, section field] pairs from the
     * tables directly, so the test holds for any installed component set.
     *
     * @return list<array{string, ?string}>
     */
    private static function expectedOrder(): array
    {
        $sectionsByComponent = [];
        $sectionRows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                com.ccda_components_field,
                sec.ccda_sections_field
            FROM ccda_sections AS sec
            INNER JOIN
                ccda_components AS com
                ON sec.ccda_components_id = com.ccda_components_id
            ORDER BY sec.ccda_sections_id
            SQL,
        );
        foreach ($sectionRows as $row) {
            $component = self::stringValue($row['ccda_components_field']);
            $sectionsByComponent[$component][] = self::nullableStringValue($row['ccda_sections_field']);
        }

        $withoutSections = [];
        $withSections = [];
        $componentRows = QueryUtils::fetchRecords(
            'SELECT ccda_components_field FROM ccda_components ORDER BY ccda_components_id',
        );
        foreach ($componentRows as $row) {
            $component = self::stringValue($row['ccda_components_field']);
            if (!isset($sectionsByComponent[$component])) {
                $withoutSections[] = [$component, null];
                continue;
            }
            foreach ($sectionsByComponent[$component] as $section) {
                $withSections[] = [$component, $section];
            }
        }

        self::assertNotSame([], $withoutSections, 'The stock install has components without sections');
        self::assertNotSame([], $withSections, 'The stock install has components with sections');

        return [...$withoutSections, ...$withSections];
    }

    private static function stringValue(mixed $value): string
    {
        self::assertIsString($value);
        return $value;
    }

    private static function nullableStringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return self::stringValue($value);
    }
}
