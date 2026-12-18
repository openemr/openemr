<?php

/**
 * Checks the published OpenAPI document against the FHIR route table
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestRoutes;

use Composer\Pcre\Preg;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class FhirOpenApiRoutesTest extends TestCase
{
    private const PROJECT_DIR = __DIR__ . '/../../../..';

    public function testEveryDocumentedFhirOperationHasARoute(): void
    {
        $undocumentedRoutes = array_diff($this->documentedOperations(), $this->routedOperations());

        $this->assertSame(
            [],
            array_values($undocumentedRoutes),
            'swagger/openemr-api.yaml documents FHIR operations that no route serves',
        );
    }

    /**
     * @return list<string> operations as "get /fhir/Patient/{uuid}"
     */
    private function routedOperations(): array
    {
        $routes = include self::PROJECT_DIR . '/apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php';
        $this->assertIsArray($routes);

        $operations = [];
        foreach (array_keys($routes) as $route) {
            $this->assertIsString($route);
            [$method, $path] = explode(' ', $route, 2);
            $operations[] = strtolower($method) . ' ' . Preg::replace('#/:(\w+)#', '/{$1}', $path);
        }
        return $operations;
    }

    /**
     * @return list<string> operations as "get /fhir/Patient/{uuid}"
     */
    private function documentedOperations(): array
    {
        $document = Yaml::parseFile(self::PROJECT_DIR . '/swagger/openemr-api.yaml');
        $this->assertIsArray($document);
        $paths = $document['paths'] ?? null;
        $this->assertIsArray($paths);

        $operations = [];
        foreach ($paths as $path => $pathItem) {
            $this->assertIsString($path);
            if (!str_starts_with($path, '/fhir/')) {
                continue;
            }
            $this->assertIsArray($pathItem);
            foreach (array_keys($pathItem) as $method) {
                $operations[] = $method . ' ' . $path;
            }
        }
        $this->assertNotSame([], $operations, 'swagger/openemr-api.yaml documents no FHIR operations');
        return $operations;
    }
}
