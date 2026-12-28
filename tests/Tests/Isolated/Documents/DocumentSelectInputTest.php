<?php

/**
 * Isolated tests for DocumentSelectInput
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\DocumentSelectInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class DocumentSelectInputTest extends TestCase
{
    // Regression for #16516: PHP without a php.ini puts cookies in $_REQUEST.
    public function testCookiesNeverSupplyCriteria(): void
    {
        $input = DocumentSelectInput::fromRequest(new Request(cookies: ['pid' => '5', 'searchparm' => 'lab']));

        $this->assertNull($input->requestedPid);
        $this->assertSame('', $input->searchParm);
        $this->assertFalse($input->searched);
    }

    public function testGetReadsTheQueryString(): void
    {
        $input = DocumentSelectInput::fromRequest(
            new Request(query: ['pid' => '5', 'searchparm' => '  lab  '], request: ['pid' => '9'])
        );

        $this->assertSame(5, $input->requestedPid);
        $this->assertSame('lab', $input->searchParm);
        $this->assertTrue($input->searched);
    }

    public function testPostReadsTheBody(): void
    {
        $request = Request::create('/document_select.php?pid=9', 'POST', ['pid' => '5', 'searchparm' => '']);
        $input = DocumentSelectInput::fromRequest($request);

        $this->assertSame(5, $input->requestedPid);
        $this->assertSame('', $input->searchParm);
        $this->assertTrue($input->searched);
    }

    public function testEmptyPidNamesNoPatient(): void
    {
        $this->assertNull(DocumentSelectInput::fromRequest(new Request(query: ['pid' => '']))->requestedPid);
    }

    public function testNonIntegerPidIsABadRequest(): void
    {
        $this->expectException(BadRequestHttpException::class);
        DocumentSelectInput::fromRequest(new Request(query: ['pid' => 'abc']));
    }

    public function testArraySearchTermIsABadRequest(): void
    {
        $this->expectException(BadRequestHttpException::class);
        DocumentSelectInput::fromRequest(new Request(query: ['searchparm' => ['x']]));
    }
}
