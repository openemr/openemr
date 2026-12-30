<?php

/**
 * Isolated tests that the X-HTTP-Method-Override header is ignored everywhere
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\HttpRestRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Nothing here turns the override off: src/Common/Http/disable_method_override.php does,
 * when the autoloader loads. These tests fail if that file is not autoloaded.
 */
final class MethodOverrideDisabledTest extends TestCase
{
    #[DataProvider('overrideProvider')]
    public function testAPostKeepsItsMethod(string $override): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'HTTP_X_HTTP_METHOD_OVERRIDE' => $override];

        foreach ([new Request(server: $server), new HttpRestRequest(server: $server)] as $request) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertTrue($request->isMethod('POST'));
        }
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function overrideProvider(): array
    {
        return [
            'GET, which could skip a POST-only check' => ['GET'],
            'PUT' => ['PUT'],
            'PATCH' => ['PATCH'],
            'DELETE' => ['DELETE'],
        ];
    }
}
