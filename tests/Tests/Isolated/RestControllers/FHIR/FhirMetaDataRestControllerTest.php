<?php

/**
 * Software metadata in the FHIR capability statement.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\FHIR;

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\R4\FHIRResource\FHIRCapabilityStatement\FHIRCapabilityStatementSoftware;
use OpenEMR\RestControllers\FHIR\FhirMetaDataRestController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class FhirMetaDataRestControllerTest extends TestCase
{
    private function softwareForManifest(string $manifest): FHIRCapabilityStatementSoftware
    {
        $root = sys_get_temp_dir() . '/fhir-metadata-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        try {
            $filesystem->dumpFile($root . '/composer.json', $manifest);
            $filesystem->dumpFile($root . '/apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php', '<?php return [];');

            $globals = OEGlobalsBag::getInstance();
            $globals->set('fileroot', $root);
            $globals->set('site_addr_oath', 'https://example.invalid');
            $globals->set('disable_translation', true);
            SessionWrapperFactory::getInstance()->setActiveSession(new Session(new MockArraySessionStorage()));

            return (new FhirMetaDataRestController())->getMetaData()->getSoftware();
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testOmitsVersionWhenComposerDoesNotDeclareOne(): void
    {
        set_error_handler(
            static fn (int $severity, string $message): never => throw new \ErrorException($message, 0, $severity),
            E_WARNING
        );
        try {
            $software = $this->softwareForManifest('{"name":"openemr/openemr"}');
        } finally {
            restore_error_handler();
        }

        self::assertJsonStringEqualsJsonString('{"name":"OpenEMR"}', json_encode($software, JSON_THROW_ON_ERROR));
    }

    public function testDeclaredVersionSerializesAsAFhirString(): void
    {
        $software = $this->softwareForManifest('{"version":"8.0.1"}');

        self::assertJsonStringEqualsJsonString('{"name":"OpenEMR","version":"8.0.1"}', json_encode($software, JSON_THROW_ON_ERROR));
        $xml = $software->xmlSerialize();
        self::assertIsString($xml);
        self::assertStringContainsString('<version value="8.0.1"', $xml);
    }
}
