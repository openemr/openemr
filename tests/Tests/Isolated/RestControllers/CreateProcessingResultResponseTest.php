<?php

/**
 * Tests for RestControllerHelper::createProcessingResultResponse()
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

final class CreateProcessingResultResponseTest extends TestCase
{
    public function testBodyMatchesJsonResponseEncoding(): void
    {
        $record = ['note' => '<b>Tom & Jerry\'s "plan"</b>'];
        $processingResult = new ProcessingResult();
        $processingResult->addData($record);

        $response = RestControllerHelper::createProcessingResultResponse(new HttpRestRequest(), $processingResult);

        $expected = new JsonResponse([
            'validationErrors' => [],
            'internalErrors' => [],
            'data' => $record,
            'links' => [],
        ]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame($expected->getContent(), (string) $response->getBody());
        $this->assertStringNotContainsString('<b>', (string) $response->getBody());
    }

    public function testPaginationLinksCarryTheSiteFromTheRequestAttribute(): void
    {
        $request = new HttpRestRequest(
            query: ['name' => 'aspirin', '_limit' => '5', '_offset' => '10'],
            attributes: ['siteId' => 'default'],
            server: ['REDIRECT_URL' => '/apis/default/api/drug'],
        );

        $first = $this->decodeFirstLink(RestControllerHelper::createProcessingResultResponse($request, new ProcessingResult(), 200, true));

        $this->assertStringStartsWith('/apis/default/api/drug?name=aspirin&site=default&_offset=', $first);
    }

    public function testPaginationLinksOmitTheSiteWhenTheRequestHasNone(): void
    {
        $request = new HttpRestRequest(
            query: ['name' => 'aspirin'],
            server: ['REDIRECT_URL' => '/apis/default/api/drug'],
        );

        $first = $this->decodeFirstLink(RestControllerHelper::createProcessingResultResponse($request, new ProcessingResult(), 200, true));

        $this->assertStringStartsWith('/apis/default/api/drug?name=aspirin&_offset=', $first);
    }

    public function testPaginationLinksReplaceThePagingParametersOfTheRequest(): void
    {
        $request = new HttpRestRequest(
            query: ['name' => 'aspirin', '_offset' => '10', '_count' => '5'],
            server: ['REDIRECT_URL' => '/apis/default/api/drug'],
        );

        $first = $this->decodeFirstLink(RestControllerHelper::createProcessingResultResponse($request, new ProcessingResult(), 200, true));

        $this->assertSame('/apis/default/api/drug?name=aspirin&_offset=0&_count=0', $first);
    }

    public function testPaginationLinksKeepThePathWithoutAnApacheRedirect(): void
    {
        $request = new HttpRestRequest(
            query: ['name' => 'aspirin'],
            server: [
                'SCRIPT_FILENAME' => '/var/www/openemr/apis/dispatch.php',
                'SCRIPT_NAME' => '/openemr/apis/dispatch.php',
                'REQUEST_URI' => '/openemr/apis/dispatch.php/default/api/drug?name=aspirin',
            ],
        );

        $first = $this->decodeFirstLink(RestControllerHelper::createProcessingResultResponse($request, new ProcessingResult(), 200, true));

        $this->assertSame('/openemr/apis/default/api/drug?name=aspirin&_offset=0&_count=0', $first);
    }

    private function decodeFirstLink(ResponseInterface $response): string
    {
        $body = Json::decode((string) $response->getBody());
        $this->assertIsArray($body);
        $links = $body['links'] ?? null;
        $this->assertIsArray($links);
        $first = $links['first'] ?? null;
        $this->assertIsString($first);
        return $first;
    }
}
