<?php

/**
 * Checks that every public RestConfig method announces its deprecation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Config;

use ErrorException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\RestControllers\Config\RestConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @deprecated since 8.7.0; delete this test along with RestConfig.
 */
final class RestConfigDeprecationTest extends TestCase
{
    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Error;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    /**
     * @param list<string|HttpRestRequest> $arguments
     */
    #[DataProvider('deprecatedCallProvider')]
    public function testMethodEmitsDeprecation(string $method, array $arguments): void
    {
        $callable = [RestConfig::class, $method];
        self::assertIsCallable($callable);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: RestConfig::' . $method . '() is deprecated');

        $callable(...$arguments);
    }

    /**
     * @return array<string, array{string, list<string|HttpRestRequest>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function deprecatedCallProvider(): array
    {
        return [
            'GetInstance' => ['GetInstance', []],
            'Init' => ['Init', []],
            'request_authorization_check' => ['request_authorization_check', [new HttpRestRequest(), 'patients', 'demo']],
            'authorization_check' => ['authorization_check', ['patients', 'demo']],
            'scope_check' => ['scope_check', ['user', 'Patient', 'read']],
            'setNotRestCall' => ['setNotRestCall', []],
            'is_fhir_request' => ['is_fhir_request', ['/default/fhir/Patient']],
            'is_portal_request' => ['is_portal_request', ['/default/portal/patient']],
            'is_api_request' => ['is_api_request', ['/default/api/facility']],
        ];
    }
}
