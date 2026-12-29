<?php

/**
 * Checks that renamed classes still load by their old names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Http\OeHttpResponse;
use PDFLabel;
use PHPUnit\Framework\TestCase;

final class LegacyClassNamesTest extends TestCase
{
    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Error;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    public function testOldNameAliasesTheNewClassAndEmitsDeprecation(): void
    {
        Deprecation::$mode = DeprecationMode::Warning;
        $triggered = null;
        set_error_handler(function (int $errno, string $errstr) use (&$triggered): bool {
            $triggered = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $exists = class_exists(self::unresolved('PDF_Label'));
        } finally {
            restore_error_handler();
        }

        self::assertTrue($exists);
        self::assertSame('Deprecated: Class PDF_Label is renamed to PDFLabel.', $triggered);
        self::assertTrue(is_a(self::unresolved('PDF_Label'), PDFLabel::class, true));
    }

    public function testOldCaseLoadsTheClassWithoutDeprecation(): void
    {
        // Split so tooling doesn't rewrite the old spelling as a class constant.
        $oldName = 'OpenEMR\\Common\\Http\\' . 'oeHttpResponse';
        self::assertTrue(class_exists(self::unresolved($oldName)));
        self::assertTrue(is_a(self::unresolved($oldName), OeHttpResponse::class, true));
    }

    public function testUnknownNameIsLeftToOtherAutoloaders(): void
    {
        self::assertFalse(class_exists(self::unresolved('No_Such_Legacy_Class')));
    }

    /**
     * Hides a class name from static analysis, which would otherwise load the
     * old name itself and trigger the deprecation while analyzing this file.
     */
    private static function unresolved(string $class): string
    {
        return $class;
    }
}
