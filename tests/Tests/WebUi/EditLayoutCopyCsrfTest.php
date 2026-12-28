<?php

/**
 * Copying layout fields requires the session token and a real target group.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EditLayoutCopyCsrfTest extends TestCase
{
    #[Test]
    public function testCopyRequiresATokenAndAKnownTargetGroup(): void
    {
        $path = dirname(__DIR__, 3) . '/interface/super/edit_layout.php';
        $source = file_get_contents($path);
        self::assertIsString($source);
        $start = strpos($source, '== "copytolayout"');
        self::assertNotFalse($start);
        $end = strpos($source, '== "deletefields"', $start);
        self::assertNotFalse($end);
        $branch = substr($source, $start, $end - $start);
        self::assertStringContainsString('CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true)', $branch);
        self::assertStringContainsString('isset($layouts[$tlayout])', $branch);
        self::assertStringContainsString('layout_group_properties', $branch);
        self::assertStringContainsString("xl('Invalid target layout or group.')", $branch);
    }
}
