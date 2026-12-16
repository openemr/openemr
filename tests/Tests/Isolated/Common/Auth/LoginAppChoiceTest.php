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

use OpenEMR\Common\Auth\LoginAppChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class LoginAppChoiceTest extends TestCase
{
    private const APPS = ['0' => 'Zero', 'Calendar' => 'Calendar', '*OpenEMR' => 'main/main_screen.php'];

    /**
     * @param array<string, string> $query
     * @param array<string, string> $body
     */
    #[DataProvider('requests')]
    public function testFromRequest(array $query, array $body, ?string $expected): void
    {
        $request = new Request($query, $body);

        $this->assertSame($expected, LoginAppChoice::fromRequest($request, self::APPS));
    }

    /**
     * @codeCoverageIgnore
     * @return iterable<string, array{array<string, string>, array<string, string>, ?string}>
     */
    public static function requests(): iterable
    {
        yield 'no app' => [[], [], null];
        yield 'query app' => [['app' => 'Calendar'], [], 'Calendar'];
        yield 'query app zero' => [['app' => '0'], [], '0'];
        yield 'post overrides query' => [['app' => '*OpenEMR'], ['app' => 'Calendar'], 'Calendar'];
        yield 'empty post blocks query' => [['app' => 'Calendar'], ['app' => ''], null];
        yield 'unconfigured app' => [['app' => 'Nope'], [], null];
    }
}
