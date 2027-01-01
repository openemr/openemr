<?php

/**
 * Checks that loading the bundled SMTP classes logs a deprecation and still defines them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class BundledSmtpDeprecationTest extends TestCase
{
    #[RunInSeparateProcess]
    #[DataProvider('fileProvider')]
    public function testLoadingTheFileLogsADeprecation(string $file, string $class): void
    {
        Deprecation::$mode = DeprecationMode::Warning;
        $triggered = [];
        set_error_handler(function (int $errno, string $errstr) use (&$triggered): bool {
            $triggered[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            require __DIR__ . '/../../../../library/classes/smtp/' . $file;
        } finally {
            restore_error_handler();
        }

        self::assertTrue(class_exists($class, false));
        self::assertSame(
            ["Deprecated: library/classes/smtp/$file is deprecated; use MyMailer, or phpmailer/phpmailer directly."],
            $triggered
        );
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fileProvider(): array
    {
        return [
            'smtp' => ['smtp.php', 'smtp_class'],
            'sasl' => ['sasl.php', 'sasl_client_class'],
        ];
    }
}
