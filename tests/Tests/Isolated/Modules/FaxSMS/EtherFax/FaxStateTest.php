<?php

/**
 * Isolated FaxState Test
 *
 * Pins the EtherFax line states, their names, how fromApi() parses a state
 * from a response, and the deprecated int constants and getFaxState() that
 * OpenEMR 8.6 shipped.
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
use OpenEMR\Modules\FaxSMS\EtherFax\FaxState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

// The faxsms module's classes are not registered in the root composer
// autoloader (the module is loaded by OpenEMR's runtime module system).
// Pull the enum file in directly so this isolated test can run without
// bootstrapping the full module loader.
require_once __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxState.php';

final class FaxStateTest extends TestCase
{
    /**
     * Each state with the name getFaxState() reported for it before the enum.
     */
    private const STATES = [
        'Idle' => 0,
        'Initializing' => 1,
        'Dialing' => 2,
        'Answering' => 3,
        'Negotiating' => 4,
        'Sending' => 5,
        'Receiving' => 6,
        'Cancelling' => 7,
        'Disconnecting' => 8,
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

    public function testEveryStateHasItsName(): void
    {
        $labels = [];
        foreach (FaxState::cases() as $case) {
            $labels[$case->label()] = $case->value;
        }

        $this->assertSame(self::STATES, $labels);
    }

    #[DataProvider('apiValueProvider')]
    public function testFromApi(mixed $value, ?FaxState $expected): void
    {
        $this->assertSame($expected, FaxState::fromApi($value));
    }

    /**
     * @return array<string, array{mixed, ?FaxState}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function apiValueProvider(): array
    {
        return [
            'idle' => [0, FaxState::IDLE],
            'highest state' => [8, FaxState::DISCONNECTING],
            'digit string' => ['5', FaxState::SENDING],
            'unknown state' => [9, null],
            'null' => [null, null],
            'empty string' => ['', null],
            'name string' => ['Sending', null],
            'false' => [false, null],
        ];
    }

    public function testDeprecatedConstantsKeepTheirIntValues(): void
    {
        foreach (self::STATES as $name => $value) {
            $constant = new ReflectionClassConstant(FaxState::class, $name);
            $this->assertSame($value, $constant->getValue(), $name);
            $this->assertTrue($constant->isDeprecated(), $name);
        }
    }

    /** @deprecated since 8.7.0; delete this test with FaxState::getFaxState(). */
    #[DataProvider('looseValueProvider')]
    public function testGetFaxStateKeepsLooseComparison(mixed $value, ?string $expected): void
    {
        $deprecations = [];
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $name = FaxState::getFaxState($value);
        } finally {
            restore_error_handler();
        }

        $this->assertSame($expected, $name);
        $this->assertSame(
            ['Deprecated: FaxState::getFaxState() is deprecated; use FaxState::fromApi($result)?->label().'],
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
            'int' => [5, 'Sending'],
            'digit string' => ['5', 'Sending'],
            'null is Idle' => [null, 'Idle'],
            'unknown state' => [9, null],
        ];
    }

    /** @deprecated since 8.7.0; delete this test with FaxState::getFaxState(). */
    public function testGetFaxStateThrowsInErrorMode(): void
    {
        Deprecation::$mode = DeprecationMode::Error;

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: FaxState::getFaxState() is deprecated');

        FaxState::getFaxState(0);
    }
}
