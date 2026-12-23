<?php

/**
 * Reading the Impression/Plan list the eye form posts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\ImpPlanStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImpPlanStoreTest extends TestCase
{
    public function testItemsKeepTheirOrderAndOnlyTheStoredFields(): void
    {
        $json = '[{"title":"Cataract OU","code":"H25.13","codetype":"ICD10","codedesc":"Age-related nuclear cataract",'
            . '"codetext":"ICD10:H25.13","plan":"Discussed surgery","PMSFH_link":"POH_0","form_id":"7","pid":"9"},'
            . '{"title":"Dry eye","plan":"Artificial tears QID"}]';

        $this->assertSame([
            [
                'title' => 'Cataract OU',
                'code' => 'H25.13',
                'codetype' => 'ICD10',
                'codedesc' => 'Age-related nuclear cataract',
                'codetext' => 'ICD10:H25.13',
                'plan' => 'Discussed surgery',
                'PMSFH_link' => 'POH_0',
            ],
            [
                'title' => 'Dry eye',
                'code' => '',
                'codetype' => '',
                'codedesc' => '',
                'codetext' => '',
                'plan' => 'Artificial tears QID',
                'PMSFH_link' => '',
            ],
        ], ImpPlanStore::parse($json));
    }

    public function testNullAndNumericFieldsBecomeText(): void
    {
        $items = ImpPlanStore::parse('[{"title":"Glaucoma suspect","plan":null,"code":365}]');

        $this->assertSame('', $items[0]['plan']);
        $this->assertSame('365', $items[0]['code']);
    }

    public function testAnEmptyListClearsTheImpressionPlan(): void
    {
        $this->assertSame([], ImpPlanStore::parse('[]'));
    }

    #[DataProvider('badListProvider')]
    public function testABadListIsRefused(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ImpPlanStore::parse($json);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badListProvider(): array
    {
        return [
            'not JSON' => ['[{"title":'],
            'empty text' => [''],
            'an object, not a list' => ['{"first":{"title":"x"}}'],
            'an empty object' => ['{}'],
            'an object with numeric keys' => ['{"0":{"title":"x"}}'],
            'an item that is an empty array' => ['[[]]'],
            'an item that is a list' => ['[["Cataract","Discussed surgery"]]'],
            'an item that is not an object' => ['["Cataract"]'],
            'a field that is not a scalar' => ['[{"title":"x","plan":["a"]}]'],
        ];
    }
}
