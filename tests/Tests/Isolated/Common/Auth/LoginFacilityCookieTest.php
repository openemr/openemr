<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\LoginFacilityCookie;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class LoginFacilityCookieTest extends TestCase
{
    /**
     * @param array<string, string|array<string>> $cookies
     */
    #[DataProvider('requests')]
    public function testFromRequest(array $cookies, bool $enabled, ?string $expected): void
    {
        $request = new Request([], [], [], $cookies);

        $this->assertSame($expected, LoginFacilityCookie::fromRequest($request, $enabled));
    }

    /**
     * @codeCoverageIgnore
     * @return iterable<string, array{array<string, string|array<string>>, bool, ?string}>
     */
    public static function requests(): iterable
    {
        yield 'no cookie' => [[], true, null];
        yield 'cookie' => [['pc_facility' => '3'], true, '3'];
        yield 'cookie ignored when disabled' => [['pc_facility' => '3'], false, null];
        yield 'array cookie is absent' => [['pc_facility' => ['3']], true, null];
    }
}
