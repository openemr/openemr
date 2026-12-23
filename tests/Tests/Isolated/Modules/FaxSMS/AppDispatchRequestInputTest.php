<?php

/**
 * Pins how FaxSMS AppDispatch::getRequest() reads the injected request.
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
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

final class AppDispatchRequestInputTest extends TestCase
{
    /**
     * @codeCoverageIgnore Fixture wiring; runs before coverage attribution.
     */
    public static function setUpBeforeClass(): void
    {
        // The module registers its PSR-4 prefix only when enabled in the
        // database, which the isolated suite does not have.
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

    public function testPostValueWinsOverQueryValue(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/?type=fax', 'POST', ['type' => 'sms']));

        self::assertSame('sms', $dispatch->getRequest('type'));
    }

    public function testQueryValueIsUsedWhenPostLacksTheParameter(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/?docid=42', 'POST', ['type' => 'sms']));

        self::assertSame('42', $dispatch->getRequest('docid'));
    }

    public function testDefaultIsReturnedWhenNeitherBagHasTheParameter(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/', 'POST'));

        self::assertNull($dispatch->getRequest('docid'));
        self::assertSame('fallback', $dispatch->getRequest('docid', 'fallback'));
    }

    public function testEmptyPostValueIsNotReplacedByQueryValue(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/?phone=5551234', 'POST', ['phone' => '']));

        self::assertSame('', $dispatch->getRequest('phone'));
    }

    public function testArrayValueReadsAsAbsent(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/?type[]=fax', 'POST', ['docid' => ['1', '2']]));

        self::assertNull($dispatch->getRequest('docid'));
        self::assertSame('fallback', $dispatch->getRequest('docid', 'fallback'));
        self::assertNull($dispatch->getRequest('type'));
    }

    public function testRouteSkipsArrayValuedQueryParameters(): void
    {
        $dispatch = $this->dispatchFor(Request::create('/?type[]=fax&_ACTION_COMMAND[]=getPending', 'POST', ['type' => 'sms']));

        self::assertSame(['sms', null], (new ReflectionMethod(AppDispatch::class, 'resolveRoute'))->invoke($dispatch));
    }

    /**
     * Build a client around $request without running AppDispatch's
     * constructor, which needs a session, globals, and the module ACL.
     */
    private function dispatchFor(Request $request): AppDispatch
    {
        $dispatch = new class extends AppDispatch {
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
        (new ReflectionProperty(AppDispatch::class, 'request'))->setValue($dispatch, $request);

        return $dispatch;
    }
}
