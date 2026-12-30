<?php

/**
 * Tests for BC\Deprecation utility.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use ErrorException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use const E_USER_DEPRECATED;

final class DeprecationTest extends TestCase
{
    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    public function testConfigureModeDefaultsToWarning(): void
    {
        Deprecation::$mode = DeprecationMode::Error;

        Deprecation::configureMode(null);

        self::assertSame(DeprecationMode::Warning, Deprecation::$mode);
    }

    public function testConfigureModeCanEnableErrors(): void
    {
        Deprecation::configureMode('error');

        self::assertSame(DeprecationMode::Error, Deprecation::$mode);
    }

    public function testFrontControllerReadsProcessEnvironmentWhenEnvIsUnavailable(): void
    {
        $script = <<<'PHP'
            $_ENV['ENVIRONMENT'] = 'development';
            if ($argv[1] === 'override') {
                $_ENV['OPENEMR_DEPRECATION_MODE'] = 'warning';
            }
            require 'src/BC/DeprecationMode.php';
            require 'src/BC/Deprecation.php';
            $_SERVER['REQUEST_URI'] = '/__no_such_resource__';
            try {
                require 'public/index.php';
            } catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
                echo OpenEMR\BC\Deprecation::$mode->name;
            }
            PHP;

        foreach (['fallback' => 'Error', 'override' => 'Warning'] as $input => $expected) {
            $process = new Process(
                [PHP_BINARY, '-d', 'variables_order=GPCS', '-r', $script, $input],
                dirname(__DIR__, 4),
                ['OPENEMR_DEPRECATION_MODE' => 'error']
            );
            $process->mustRun();

            self::assertSame($expected, $process->getOutput(), $input);
        }
    }

    #[WithoutErrorHandler]
    public function testEmitInWarningModeTriggersDeprecation(): void
    {
        Deprecation::$mode = DeprecationMode::Warning;

        $triggered = null;
        set_error_handler(function (int $errno, string $errstr) use (&$triggered): bool {
            $triggered = ['errno' => $errno, 'errstr' => $errstr];
            return true;
        });

        try {
            Deprecation::emit('test message');
        } finally {
            restore_error_handler();
        }

        self::assertNotNull($triggered, 'Deprecation should have been triggered');
        self::assertSame(E_USER_DEPRECATED, $triggered['errno'], 'Error level should be E_USER_DEPRECATED');
        self::assertSame('Deprecated: test message', $triggered['errstr'], 'Error message should match');
    }

    public function testEmitInErrorModeThrowsErrorException(): void
    {
        Deprecation::$mode = DeprecationMode::Error;

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: test message');

        Deprecation::emit('test message');
    }
}
