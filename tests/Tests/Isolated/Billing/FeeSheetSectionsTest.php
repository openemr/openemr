<?php

/**
 * Isolated tests for which fee sheet sections start folded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetSections;
use OpenEMR\Services\Globals\CollapsedSections;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class FeeSheetSectionsTest extends TestCase
{
    public function testSectionsTheUserNeverFoldedStartOpen(): void
    {
        $sections = new FeeSheetSections(new CollapsedSections(), false);

        $this->assertFalse($sections->isCollapsed(FeeSheetSections::PRICE_LEVEL));
        $this->assertFalse($sections->isCollapsed(FeeSheetSections::SELECT_CODE));
        $this->assertFalse($sections->isCollapsed(FeeSheetSections::CODE_SEARCH));
    }

    public function testEachSectionFollowsItsOwnSavedChoice(): void
    {
        $sections = new FeeSheetSections(
            new CollapsedSections([FeeSheetSections::PRICE_LEVEL, FeeSheetSections::CODE_SEARCH]),
            false,
        );

        $this->assertTrue($sections->isCollapsed(FeeSheetSections::PRICE_LEVEL));
        $this->assertFalse($sections->isCollapsed(FeeSheetSections::SELECT_CODE));
        $this->assertTrue($sections->isCollapsed(FeeSheetSections::CODE_SEARCH));
    }

    public function testSearchResultsOpenOnlyTheSearchSection(): void
    {
        $sections = new FeeSheetSections(
            new CollapsedSections([FeeSheetSections::PRICE_LEVEL, FeeSheetSections::CODE_SEARCH]),
            true,
        );

        $this->assertTrue($sections->isCollapsed(FeeSheetSections::PRICE_LEVEL));
        $this->assertFalse($sections->isCollapsed(FeeSheetSections::CODE_SEARCH));
    }

    public function testKeysAreUserSettingExpandKeys(): void
    {
        foreach ([FeeSheetSections::PRICE_LEVEL, FeeSheetSections::SELECT_CODE, FeeSheetSections::CODE_SEARCH] as $key) {
            $this->assertStringEndsWith('_expand', $key);
        }
    }
}
