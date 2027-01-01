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
use OpenEMR\BC\LegacyClassNames;
use OpenEMR\Common\Http\OeHttpResponse;
use OpenEMR\Pdf\PdfLabel;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
        self::assertSame('Deprecated: Class PDF_Label is renamed to ' . PdfLabel::class . '.', $triggered);
        self::assertTrue(is_a(self::unresolved('PDF_Label'), PdfLabel::class, true));
    }

    /**
     * On a case-sensitive filesystem, Composer finds a PSR-4 file only under
     * the exact spelling. The stand-in loader below does the same, so the
     * test behaves alike on any filesystem.
     */
    #[RunInSeparateProcess]
    public function testOldCaseLoadsTheClassWithoutDeprecation(): void
    {
        // Split so tooling doesn't rewrite the old spelling as a class constant.
        $oldName = 'OpenEMR\\Common\\Http\\' . 'oeHttpResponse';
        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        spl_autoload_register(static function (string $class) use ($loaders): void {
            if ($class !== OeHttpResponse::class) {
                return;
            }
            foreach ($loaders as $loader) {
                $loader($class);
            }
        });
        spl_autoload_register(LegacyClassNames::load(...));
        try {
            $exists = class_exists(self::unresolved($oldName));
        } finally {
            foreach (spl_autoload_functions() as $loader) {
                spl_autoload_unregister($loader);
            }
            foreach ($loaders as $loader) {
                spl_autoload_register($loader);
            }
        }

        self::assertTrue($exists);
        self::assertTrue(is_a(self::unresolved($oldName), OeHttpResponse::class, true));
    }

    /**
     * Type declarations and instanceof never autoload, so the old name has to
     * exist as soon as the new class loads.
     */
    #[RunInSeparateProcess]
    public function testNewClassLoadedFirstStillSatisfiesOldNameTypeChecks(): void
    {
        self::assertTrue(class_exists(PdfLabel::class));

        self::assertTrue(class_exists(self::unresolved('PDF_Label'), false));
        self::assertTrue(is_a(PdfLabel::class, self::unresolved('PDF_Label'), true));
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
