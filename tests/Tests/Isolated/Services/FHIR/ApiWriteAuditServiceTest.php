<?php

/**
 * Tests FHIR API write audit eligibility and query-log handling.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar
 * @copyright Copyright (c) 2026 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FHIR\ApiWriteAction;
use OpenEMR\Services\FHIR\ApiWriteAuditService;
use OpenEMR\Tests\Isolated\Common\Database\FakeAuditedConnection;
use OpenEMR\Tests\Isolated\Common\Database\FakeRecordSet;
use PHPUnit\Framework\TestCase;

class ApiWriteAuditServiceTest extends TestCase
{
    private FakeAuditedConnection $connection;

    private mixed $previousAdodb;

    private mixed $previousLastError;

    public static function setUpBeforeClass(): void
    {
        if (!defined('OPENEMR_STATIC_ANALYSIS')) {
            define('OPENEMR_STATIC_ANALYSIS', true);
        }
    }

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->previousAdodb = $globals->get('adodb');
        $this->previousLastError = $globals->get('last_mysql_error');
        $this->connection = new FakeAuditedConnection();
        $this->connection->result = new FakeRecordSet([['id' => 42]]);
        $globals->set('adodb', ['db' => $this->connection]);
        $globals->set('last_mysql_error', '');
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set('adodb', $this->previousAdodb);
        $globals->set('last_mysql_error', $this->previousLastError);
    }

    public function testOnlyOAuthRequestsWithClientTokenAndRequiredScopeAreAudited(): void
    {
        $service = new ApiWriteAuditService();
        $request = HttpRestRequest::create('/apis/default/fhir/Condition', 'POST');
        self::assertFalse($service->shouldAudit($request));

        $request->setClientId('test-client');
        $request->setAccessTokenId('test-token');
        $request->setRequestRequiredScope(ScopeEntity::createFromString('user/Condition.write'));
        self::assertTrue($service->shouldAudit($request));

        $request->setIsLocalApi(true);
        self::assertFalse($service->shouldAudit($request));
    }

    public function testRecordSuccessfulWriteSkipsSqlAuditForSensitiveBinds(): void
    {
        $request = HttpRestRequest::create('/apis/default/fhir/Condition', 'POST');
        $request->setClientId('test-client');
        $request->setAccessTokenId('secret-token');
        $request->setRequestRequiredScope(ScopeEntity::createFromString('user/Condition.write'));

        $auditId = (new ApiWriteAuditService())->recordSuccessfulWrite(
            $request,
            'Condition',
            'test-resource-uuid',
            ApiWriteAction::Create,
            null,
            null,
            null,
            1
        );

        self::assertSame(42, $auditId);
        self::assertSame([], $this->connection->auditedCalls);
        self::assertCount(2, $this->connection->noLogCalls);
        self::assertStringContainsString('INSERT INTO `api_write_audit`', $this->connection->noLogCalls[0][0]);
        self::assertIsArray($this->connection->noLogCalls[0][1]);
        self::assertSame('secret-token', $this->connection->noLogCalls[0][1][7] ?? null);
        self::assertSame('SELECT LAST_INSERT_ID() AS `id`', $this->connection->noLogCalls[1][0]);
    }
}
