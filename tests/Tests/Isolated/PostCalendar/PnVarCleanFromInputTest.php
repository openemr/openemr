<?php

/**
 * pnVarCleanFromInput() reads from the current request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar;

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('postcalendar')]
final class PnVarCleanFromInputTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../../../interface/main/calendar/includes/pnAPI.php';
    }

    protected function tearDown(): void
    {
        CurrentRequest::reset();
    }

    public function testReadsEachSource(): void
    {
        CurrentRequest::set(new HttpRestRequest(
            query: ['func' => 'view'],
            request: ['pc_keywords' => 'smith'],
            cookies: ['pc_facility' => '3'],
        ));

        self::assertSame(['view', 'smith', '3'], pnVarCleanFromInput('func', 'pc_keywords', 'pc_facility'));
    }

    /** The category admin form posts id[], name[], del[] and similar fields. */
    public function testKeepsArrayParameters(): void
    {
        CurrentRequest::set(new HttpRestRequest(request: ['id' => ['5', '9'], 'active' => ['5' => '1']]));

        self::assertSame([['5', '9'], ['5' => '1']], pnVarCleanFromInput('id', 'active'));
    }

    public function testQueryWinsOverBodyAndBodyWinsOverCookies(): void
    {
        CurrentRequest::set(new HttpRestRequest(
            query: ['a' => 'query'],
            request: ['a' => 'body', 'b' => 'body'],
            cookies: ['a' => 'cookie', 'b' => 'cookie'],
        ));

        self::assertSame(['query', 'body'], pnVarCleanFromInput('a', 'b'));
    }

    public function testSingleNameReturnsTheBareValue(): void
    {
        CurrentRequest::set(new HttpRestRequest(query: ['print' => '0', 'Date' => '']));

        self::assertSame('0', pnVarCleanFromInput('print'));
        self::assertSame('', pnVarCleanFromInput('Date'));
        self::assertNull(pnVarCleanFromInput('viewtype'));
    }

    public function testIgnoresGlobalVariablesOfTheSameName(): void
    {
        CurrentRequest::set(new HttpRestRequest());
        $GLOBALS['pc_topic'] = 'from a global';

        try {
            self::assertNull(pnVarCleanFromInput('pc_topic'));
        } finally {
            unset($GLOBALS['pc_topic']);
        }
    }
}
