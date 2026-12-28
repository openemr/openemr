<?php

/**
 * Code column of the Eye Exam's prior-visit Impression/Plan view.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\ImpPlanCode;
use PHPUnit\Framework\TestCase;

final class ImpPlanCodeTest extends TestCase
{
    public function testPlainCodeIsUnchanged(): void
    {
        self::assertSame('H40.1131', ImpPlanCode::html('H40.1131'));
    }

    public function testMarkupInACodeIsEscaped(): void
    {
        self::assertSame('&lt;b&gt;H40&lt;/b&gt;', ImpPlanCode::html('<b>H40</b>'));
    }

    public function testSavedPlaceholderShowsTheLabel(): void
    {
        // The exact string build_IMPPLAN in eye_base.php saves for an uncoded item
        $saved = "<i class='fa fa-search-plus'></i>&nbsp;Code";
        self::assertSame($saved, ImpPlanCode::html($saved));
    }

    public function testMissingCodeIsEmpty(): void
    {
        self::assertSame('', ImpPlanCode::html(null));
        self::assertSame('', ImpPlanCode::html(''));
    }
}
