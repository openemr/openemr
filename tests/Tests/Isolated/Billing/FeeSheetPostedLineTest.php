<?php

/**
 * Isolated tests for matching a posted fee sheet line to the saved line it was drawn for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetPostedLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class FeeSheetPostedLineTest extends TestCase
{
    public function testTheSameServiceLineIsUsed(): void
    {
        $posted = ['id' => '9', 'units' => '1', 'justify' => 'ICD10|D46.9'];

        $this->assertSame($posted, FeeSheetPostedLine::forSavedLine($posted, 'id', '9'));
        $this->assertSame($posted, FeeSheetPostedLine::forSavedLine($posted, 'id', 9));
    }

    public function testTheSameProductLineIsUsed(): void
    {
        $posted = ['sale_id' => '41', 'units' => '2', 'del' => '1'];

        $this->assertSame($posted, FeeSheetPostedLine::forSavedLine($posted, 'sale_id', 41));
    }

    /**
     * @return array<string, array{mixed, string, mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notTheSameLineProvider(): array
    {
        return [
            // The page was drawn for another visit: its line 0 is another billing line.
            'another visit\'s line' => [['id' => '9', 'justify' => 'ICD10|D46.9'], 'id', '11'],
            'another sale' => [['sale_id' => '40'], 'sale_id', 41],
            // A line added on the page but not saved yet has no id.
            'new line' => [['id' => '', 'code' => '99213'], 'id', '11'],
            'no id field' => [['code' => '99213'], 'id', '11'],
            'nothing posted' => [null, 'id', '11'],
            'not a line' => ['9', 'id', '9'],
            'id not a number' => [['id' => '9x'], 'id', '9'],
            'zero ids' => [['id' => '0'], 'id', 0],
            'saved id missing' => [['id' => '9'], 'id', null],
        ];
    }

    #[DataProvider('notTheSameLineProvider')]
    public function testAnotherLineIsNotUsed(mixed $posted, string $idKey, mixed $savedId): void
    {
        $this->assertNull(FeeSheetPostedLine::forSavedLine($posted, $idKey, $savedId));
    }
}
