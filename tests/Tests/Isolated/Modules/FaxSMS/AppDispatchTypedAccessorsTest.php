<?php

/**
 * Tests for the FaxSMS AppDispatch typed request and session accessors.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AppDispatchTypedAccessorsTest extends TestCase
{
    /**
     * The module manager registers the module's PSR-4 prefix at runtime, and
     * the isolated suite doesn't run the module manager.
     *
     * @codeCoverageIgnore Fixture wiring; runs before coverage attribution.
     */
    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'OpenEMR\\Modules\\FaxSMS\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-faxsms/src/'
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function valueProvider(): array
    {
        return [
            'string value' => [['key' => '5551234567'], '5551234567'],
            'empty string' => [['key' => ''], ''],
            'zero string' => [['key' => '0'], '0'],
            'missing' => [[], 'fallback'],
            'array' => [['key' => ['5551234567']], 'fallback'],
            'int' => [['key' => 42], 'fallback'],
            'null' => [['key' => null], 'fallback'],
        ];
    }

    /**
     * @param array<string, mixed> $request
     */
    #[DataProvider('valueProvider')]
    public function testGetRequestString(array $request, string $expected): void
    {
        $subject = $this->createDispatch();
        (new ReflectionProperty(AppDispatch::class, '_request'))->setValue($subject, $request);

        self::assertSame($expected, $subject->getRequestString('key', 'fallback'));
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('valueProvider')]
    public function testGetSessionString(array $values, string $expected): void
    {
        $session = new Session(new MockArraySessionStorage());
        foreach ($values as $name => $value) {
            $session->set($name, $value);
        }
        $subject = $this->createDispatch();
        (new ReflectionProperty(AppDispatch::class, '_session'))->setValue($subject, $session);

        self::assertSame($expected, $subject->getSessionString('key', 'fallback'));
    }

    public function testDefaultIsEmptyString(): void
    {
        $subject = $this->createDispatch();
        (new ReflectionProperty(AppDispatch::class, '_request'))->setValue($subject, []);

        self::assertSame('', $subject->getRequestString('key'));
    }

    /**
     * Build a dispatcher without running AppDispatch::__construct(), which
     * dispatches the request and exits.
     */
    private function createDispatch(): AppDispatch
    {
        return new class extends AppDispatch {
            public function __construct()
            {
            }

            /** @codeCoverageIgnore Stub satisfies abstract contract. */
            public function authenticate(): string|int|bool
            {
                return false;
            }

            /** @codeCoverageIgnore Stub satisfies abstract contract. */
            public function sendFax(): bool
            {
                return false;
            }

            /** @codeCoverageIgnore Stub satisfies abstract contract. */
            public function sendSMS(): mixed
            {
                return null;
            }

            /** @codeCoverageIgnore Stub satisfies abstract contract. */
            public function sendEmail(): mixed
            {
                return null;
            }

            /** @codeCoverageIgnore Stub satisfies abstract contract. */
            public function fetchReminderCount(): string|bool
            {
                return false;
            }
        };
    }
}
