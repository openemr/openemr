<?php

/**
 * The line count the eye exam's PMSFH panel and report balance columns with.
 *
 * Each section counts its shown items plus a title and a spacer. The first
 * section used to count only its title, and SocHx entries marked
 * not_applicable still counted in the panel.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\PmsfhLineCount;
use PHPUnit\Framework\TestCase;

final class PmsfhLineCountTest extends TestCase
{
    /**
     * @return array<string, array<array-key, mixed>>
     */
    private static function pmsfh(): array
    {
        return [
            'CHRONIC' => [['title' => 'Glaucoma']],
            'POH' => [['title' => 'Glaucoma'], ['title' => 'Cataract']],
            'Eye Meds' => [['title' => 'Latanoprost']],
            'SOCH' => [
                'tobacco' => ['display' => 'Current'],
                'alcohol' => ['display' => ''],
                'exercise_patterns' => ['display' => 'not_applicable'],
            ],
            'FH' => [
                'glaucoma' => ['display' => 'father'],
                'cataract' => ['display' => ''],
            ],
            'ROS' => [
                'ROSGENERAL' => ['display' => 'fatigue'],
                'ROSHEENT' => ['title' => 'HEENT'],
            ],
        ];
    }

    public function testEverySectionCountsItsShownItemsTitleAndSpacer(): void
    {
        $count = PmsfhLineCount::count(self::pmsfh());

        $this->assertSame(
            ['CHRONIC' => 2, 'POH' => 3, 'Eye Meds' => 2, 'SOCH' => 2, 'FH' => 2, 'ROS' => 2],
            $count->sections,
        );
        // Shown items 1 + 2 + 1 + 1 + 1 + 1, plus 2 lines for each of 6 sections.
        $this->assertSame(19, $count->total);
    }

    public function testSkippedSectionsAreNotCounted(): void
    {
        $count = PmsfhLineCount::count(self::pmsfh(), ['CHRONIC', 'Eye Meds']);

        $this->assertSame(['POH' => 3, 'SOCH' => 2, 'FH' => 2, 'ROS' => 2], $count->sections);
        $this->assertSame(13, $count->total);
    }

    public function testEmptySectionsCountTheirTitleAndSpacer(): void
    {
        $count = PmsfhLineCount::count(['POH' => [], 'ROS' => []]);

        $this->assertSame(['POH' => 1, 'ROS' => 1], $count->sections);
        $this->assertSame(4, $count->total);
    }
}
