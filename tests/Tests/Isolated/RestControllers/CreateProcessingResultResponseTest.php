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
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;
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
}
