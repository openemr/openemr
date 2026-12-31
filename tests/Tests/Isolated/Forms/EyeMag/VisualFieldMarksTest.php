<?php

/**
 * The visual field marks on the eye exam report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\VisualFieldMarks;
use PHPUnit\Framework\TestCase;

final class VisualFieldMarksTest extends TestCase
{
    public function testADefectIsAnXInItsOwnQuadrant(): void
    {
        $this->assertSame(
            [1 => 'X', 2 => 'O', 3 => 'O', 4 => 'X'],
            VisualFieldMarks::forEye('1', '0', null, 1),
        );
    }

    public function testTheMarksNeedNoEscaping(): void
    {
        foreach (VisualFieldMarks::forEye('1', '0', '1', '0') as $mark) {
            $this->assertSame($mark, htmlspecialchars($mark));
        }
    }

    public function testAnyDefect(): void
    {
        $this->assertTrue(VisualFieldMarks::anyDefect('0', '0', '0', '0', '0', '0', '0', '1'));
        $this->assertFalse(VisualFieldMarks::anyDefect('0', '', null, 0, '0', '0', '0', '0'));
    }
}
