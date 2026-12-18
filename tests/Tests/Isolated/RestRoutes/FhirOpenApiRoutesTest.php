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
use OpenEMR\RestControllers\RestControllerHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class FhirOpenApiRoutesTest extends TestCase
{
    private const PROJECT_DIR = __DIR__ . '/../../../..';

    public function testEveryDocumentedFhirOperationHasARoute(): void
    {
        $unroutedOperations = array_diff($this->documentedOperations(), $this->routedOperations());

        $this->assertSame(
            [],
            array_values($unroutedOperations),
            'swagger/openemr-api.yaml documents FHIR operations that no route serves',
        );
    }

    public function testEveryServedFhirOperationIsDocumented(): void
    {
        $undocumentedOperations = array_diff($this->routedOperations(), $this->documentedOperations());

        $this->assertSame(
            [],
            array_values($undocumentedOperations),
            'FHIR routes serve operations that swagger/openemr-api.yaml does not document',
        );
    }

    /**
     * Leaves out the writes registered through fhirWriteNotImplemented(), which
     * only answer 405 and are kept out of the CapabilityStatement too.
     *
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
            if ($this->isUnimplementedWrite($method, $path)) {
                continue;
            }
            $operations[] = strtolower($method) . ' ' . Preg::replace('#/:(\w+)#', '/{$1}', $path);
        }
        $this->assertNotSame([], $operations, 'the FHIR route table serves no operations');
        return $operations;
    }

    /**
     * Matches only the create and update interactions, so an operation such as
     * POST /fhir/DocumentReference/$docref stays in.
     */
    private function isUnimplementedWrite(string $method, string $path): bool
    {
        if (!Preg::isMatch('#^/fhir/(\w+)(/:uuid)?$#', $path, $matches)) {
            return false;
        }
        $isInteractionPath = match ($method) {
            'POST' => $matches[2] === null,
            'PUT' => $matches[2] !== null,
            default => false,
        };
        return $isInteractionPath && RestControllerHelper::isUnimplementedFhirWrite($matches[1], $method);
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
