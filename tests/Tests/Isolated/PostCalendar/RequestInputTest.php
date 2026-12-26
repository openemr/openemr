<?php

/**
 * RequestInput reads PostCalendar parameters from a request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar;

use OpenEMR\PostCalendar\RequestInput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('postcalendar')]
final class RequestInputTest extends TestCase
{
    public function testReadsEachSource(): void
    {
        $input = new RequestInput(new Request(
            query: ['func' => 'view'],
            request: ['pc_keywords' => 'smith'],
            cookies: ['pc_facility' => '3'],
        ));

        self::assertSame('view', $input->get('func'));
        self::assertSame('smith', $input->get('pc_keywords'));
        self::assertSame('3', $input->get('pc_facility'));
    }

    /** The category admin form posts id[], name[], del[] and similar fields. */
    public function testKeepsArrayParameters(): void
    {
        $input = new RequestInput(new Request(request: ['id' => ['5', '9'], 'active' => ['5' => '1']]));

        self::assertSame(['5', '9'], $input->get('id'));
        self::assertSame(['5' => '1'], $input->get('active'));
    }

    public function testQueryWinsOverBodyAndBodyWinsOverCookies(): void
    {
        $input = new RequestInput(new Request(
            query: ['a' => 'query'],
            request: ['a' => 'body', 'b' => 'body'],
            cookies: ['a' => 'cookie', 'b' => 'cookie'],
        ));

        self::assertSame('query', $input->get('a'));
        self::assertSame('body', $input->get('b'));
    }

    public function testKeepsFalsyStringsAndReturnsNullWhenMissing(): void
    {
        $input = new RequestInput(new Request(query: ['print' => '0', 'Date' => '']));

        self::assertSame('0', $input->get('print'));
        self::assertSame('', $input->get('Date'));
        self::assertNull($input->get('viewtype'));
    }
}
