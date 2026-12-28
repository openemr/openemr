<?php

/**
 * Isolated FaxResult Test
 *
 * Pins the EtherFax result codes, the names the module shows for them, how
 * fromApi() parses a code from a response, and the deprecated int constants
 * and getFaxResult() that OpenEMR 8.6 shipped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\EtherFax;

use ErrorException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

// The faxsms module's classes are not registered in the root composer
// autoloader (the module is loaded by OpenEMR's runtime module system).
// Pull the enum file in directly so this isolated test can run without
// bootstrapping the full module loader.
require_once __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxResult.php';

final class FaxResultTest extends TestCase
{
    /**
     * Each code with the name getFaxResult() reported for it before the enum.
     */
    private const CODES = [
        'Success' => 0,
        'Error' => 1,
        'InProgress' => 2,
        'LineBusy' => 3,
        'LineDead' => 4,
        'LineFailure' => 5,
        'NoDialTone' => 6,
        'NoAnswer' => 7,
        'InvalidOrMissingNumber' => 8,
        'InvalidOrMissingFile' => 9,
        'InvalidChannel' => 10,
        'UnexpectedDisconnect' => 11,
        'NoChannelsAvailable' => 12,
        'ChannelUnavailable' => 13,
        'NothingToCancel' => 14,
        'DeviceTimeout' => 15,
        'DeviceBusy' => 16,
        'NotFaxMachine' => 17,
        'IncompatibleFaxMachine' => 18,
        'FileError' => 19,
        'FileNotFound' => 20,
        'FileUnsupported' => 21,
        'CallCollision' => 22,
        'Cancelled' => 23,
        'CallBlocked' => 24,
        'DestinationBlackListed' => 25,
        'Unauthorized' => 100,
        'InvalidParameter' => 101,
        'NotImplemented' => 102,
        'ItemNotFound' => 103,
    ];

    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    public function testEveryCodeHasItsName(): void
    {
        $labels = [];
        foreach (FaxResult::cases() as $case) {
            $labels[$case->label()] = $case->value;
        }

        $this->assertSame(self::CODES, $labels);
    }

    #[DataProvider('apiValueProvider')]
    public function testFromApi(mixed $value, ?FaxResult $expected): void
    {
        $this->assertSame($expected, FaxResult::fromApi($value));
    }

    /**
     * @return array<string, array{mixed, ?FaxResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function apiValueProvider(): array
    {
        return [
            'success' => [0, FaxResult::SUCCESS],
            'in progress' => [2, FaxResult::IN_PROGRESS],
            'highest code' => [103, FaxResult::ITEM_NOT_FOUND],
            'digit string' => ['2', FaxResult::IN_PROGRESS],
            'zero string' => ['0', FaxResult::SUCCESS],
            'unknown code' => [26, null],
            'negative code' => [-1, null],
            'null' => [null, null],
            'empty string' => ['', null],
            'padded string' => [' 2', null],
            'signed string' => ['+2', null],
            'name string' => ['InProgress', null],
            'float' => [2.0, null],
            'false' => [false, null],
            'true' => [true, null],
        ];
    }

    public function testDeprecatedConstantsKeepTheirIntValues(): void
    {
        foreach (self::CODES as $name => $value) {
            $constant = new ReflectionClassConstant(FaxResult::class, $name);
            $this->assertSame($value, $constant->getValue(), $name);
            $this->assertTrue($constant->isDeprecated(), $name);
        }
    }

    /** @deprecated since 8.7.0; delete this test with FaxResult::getFaxResult(). */
    #[DataProvider('looseValueProvider')]
    public function testGetFaxResultKeepsLooseComparison(mixed $value, ?string $expected): void
    {
        $deprecations = [];
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $name = FaxResult::getFaxResult($value);
        } finally {
            restore_error_handler();
        }

        $this->assertSame($expected, $name);
        $this->assertSame(
            ['Deprecated: FaxResult::getFaxResult() is deprecated; use FaxResult::fromApi($result)?->label().'],
            $deprecations,
        );
    }

    /**
     * @return array<string, array{mixed, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function looseValueProvider(): array
    {
        return [
            'int' => [2, 'InProgress'],
            'digit string' => ['2', 'InProgress'],
            'null is Success' => [null, 'Success'],
            'false is Success' => [false, 'Success'],
            'unknown code' => [26, null],
        ];
    }

    /** @deprecated since 8.7.0; delete this test with FaxResult::getFaxResult(). */
    public function testGetFaxResultThrowsInErrorMode(): void
    {
        Deprecation::$mode = DeprecationMode::Error;

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: FaxResult::getFaxResult() is deprecated');

        FaxResult::getFaxResult(0);
    }
}
