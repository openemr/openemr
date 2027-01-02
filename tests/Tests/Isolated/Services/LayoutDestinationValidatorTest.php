<?php

/**
 * Isolated unit tests for LayoutDestinationValidator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\LayoutDestinationValidator;
use PHPUnit\Framework\TestCase;

final class LayoutDestinationValidatorTest extends TestCase
{
    public function testRejectsEmptyOrUnknownLayoutWithoutQuerying(): void
    {
        $queried = false;
        $validator = new LayoutDestinationValidator(
            static function () use (&$queried): bool {
                $queried = true;

                return true;
            }
        );

        $this->assertFalse($validator->hasValidTargetGroup('', '1', ['DEM' => 'Demographics']));
        $this->assertFalse($validator->hasValidTargetGroup('DEM', '', ['DEM' => 'Demographics']));
        $this->assertFalse($validator->hasValidTargetGroup('OTHER', '1', ['DEM' => 'Demographics']));
        $this->assertFalse($queried);
    }

    public function testAcceptsTrailingSpaceLayoutIdWhenGroupExists(): void
    {
        $seen = [];
        $validator = new LayoutDestinationValidator(
            static function (string $layoutId, string $groupId) use (&$seen): bool {
                $seen = [$layoutId, $groupId];

                return $layoutId === 'LBF1 ' && $groupId === '2';
            }
        );

        $this->assertTrue($validator->hasValidTargetGroup('LBF1 ', '2', ['LBF1 ' => 'Custom']));
        $this->assertSame(['LBF1 ', '2'], $seen);
        $this->assertFalse($validator->hasValidTargetGroup('LBF1 ', '9', ['LBF1 ' => 'Custom']));
    }
}
