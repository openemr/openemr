<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs\PatientTabs;

use OpenEMR\Tabs\PatientTabs\PatientTabLimitResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
class PatientTabLimitResponseTest extends TestCase
{
    private static function twig(): Environment
    {
        return new Environment(new ArrayLoader(['patient_tabs/limit_reached.html.twig' => 'limit page {{ max }}']));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function requestProvider(): array
    {
        return [
            'a frame loading a page' => [['HTTP_SEC_FETCH_DEST' => 'iframe'], true],
            'the window loading a page' => [['HTTP_SEC_FETCH_DEST' => 'document'], true],
            'a script request' => [['HTTP_SEC_FETCH_DEST' => 'empty'], false],
            'jQuery ajax from an older browser' => [['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], false],
            'a page load from an older browser' => [[], true],
        ];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('requestProvider')]
    public function testAPageLoadGetsThePageAndAScriptGetsJson(array $server, bool $page): void
    {
        $response = PatientTabLimitResponse::create(Request::create('/x', 'GET', server: $server), 4, self::twig());

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('4', $response->headers->get(PatientTabLimitResponse::HEADER));
        if ($page) {
            self::assertSame('limit page 4', $response->getContent());
            self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        } else {
            self::assertSame(['error' => 'limit', 'max' => 4], json_decode((string) $response->getContent(), true));
        }
    }
}
