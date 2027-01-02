<?php

/**
 * Tests for named action-argument resolution in Controller::dispatch().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

use OpenEMR\Billing\X12PartnerController;
use OpenEMR\Core\ControllerActionArguments;
use OpenEMR\Core\PracticeSettingsController;
use OpenEMR\Documents\DocumentController;
use OpenEMR\Tests\Isolated\Core\Fixture\RecordingController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

#[Group('isolated')]
#[Group('core')]
final class ControllerActionArgumentsIsolatedTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 4) . '/controllers/C_Document.class.php';
        require_once dirname(__DIR__, 4) . '/controllers/C_PracticeSettings.class.php';
        require_once dirname(__DIR__, 4) . '/controllers/C_X12Partner.class.php';
    }

    /**
     * @param array<string, string> $params
     * @param array{mixed, mixed, mixed} $expected
     */
    #[DataProvider('parameterOrderProvider')]
    public function testMatchesParametersByNameRegardlessOfOrder(array $params, array $expected): void
    {
        $controller = self::recordingController();

        $arguments = ControllerActionArguments::resolve($controller, 'record', $params);

        $this->assertSame($expected, $controller->record(...$arguments));
    }

    /**
     * @return array<string, array{array<string, string>, array{mixed, mixed, mixed}}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function parameterOrderProvider(): array
    {
        return [
            'canonical order' => [
                ['patient_id' => '17', 'document_id' => '99', 'as_file' => 'false'],
                ['17', '99', 'false'],
            ],
            'reversed order' => [
                ['as_file' => 'false', 'document_id' => '99', 'patient_id' => '17'],
                ['17', '99', 'false'],
            ],
            'document first' => [
                ['document_id' => '99', 'patient_id' => '17'],
                ['17', '99', true],
            ],
            'extra parameters around and between' => [
                ['extra' => 'x', 'document_id' => '99', 'blahblah' => '123', 'patient_id' => '17', 'patient_name' => 'Test', 'as_file' => 'false'],
                ['17', '99', 'false'],
            ],
            'empty value becomes null' => [
                ['document_id' => '99', 'patient_id' => ''],
                [null, '99', true],
            ],
            'unknown parameters are ignored' => [
                ['referer_flag' => '1', 'patient_id' => '17', 'document_id' => '99'],
                ['17', '99', true],
            ],
        ];
    }

    public function testVariadicParameterCollectsUnknownParameters(): void
    {
        $controller = self::recordingController();

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'recordWithExtra',
            ['extra_b' => 'b', 'arg' => 'list', 'extra_a' => 'a'],
        );

        $this->assertSame(
            ['arg' => 'list', 'extra_b' => 'b', 'extra_a' => 'a'],
            $arguments,
        );
        $this->assertSame(
            ['list', ['extra_b' => 'b', 'extra_a' => 'a']],
            $controller->recordWithExtra(...$arguments),
        );
    }

    public function testPositionalListKeepsItsOrder(): void
    {
        $controller = self::recordingController();

        $arguments = ControllerActionArguments::resolve($controller, 'record', ['17', '99', 'false']);

        $this->assertSame(['17', '99', 'false'], $arguments);
        $this->assertSame(['17', '99', 'false'], $controller->record(...$arguments));
    }

    public function testNonZeroBasedNumericListKeepsItsOrder(): void
    {
        $controller = self::recordingController();

        $arguments = ControllerActionArguments::resolve($controller, 'record', [1 => '17', 2 => '99', 3 => 'false']);

        $this->assertSame(['17', '99', 'false'], $arguments);
        $this->assertSame(['17', '99', 'false'], $controller->record(...$arguments));
    }

    /**
     * @param array<int|string, string> $params
     */
    #[DataProvider('missingRequiredParameterProvider')]
    public function testMissingRequiredParameterIsRejected(array $params, string $missing): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage("Missing required parameter '{$missing}'");

        ControllerActionArguments::resolve(self::recordingController(), 'record', $params);
    }

    /**
     * @return array<string, array{array<int|string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingRequiredParameterProvider(): array
    {
        return [
            'no parameters' => [[], 'patient_id'],
            'one of two' => [['document_id' => '99'], 'patient_id'],
            'positional list too short' => [['17'], 'document_id'],
            'unrecognized names are not guessed by order' => [['document' => '99', 'patient' => '17'], 'patient_id'],
            'an extra parameter does not fill the gap' => [['referer_flag' => '1', 'patient_id' => '17', 'doc' => '99'], 'document_id'],
        ];
    }

    public function testExtraParameterDoesNotReplaceMatchedRequiredParameter(): void
    {
        $controller = self::recordingController();

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'record',
            ['document_id' => '99', 'extra' => 'x', 'patient_id' => '17'],
        );

        $this->assertSame(['patient_id' => '17', 'document_id' => '99'], $arguments);
    }

    public function testDocumentViewAcceptsDocumentIdAlias(): void
    {
        $controller = self::reflectionController(DocumentController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'view_action',
            ['document_id' => '99', 'patient_id' => '17', 'extra' => 'ignored'],
        );

        $this->assertSame(['patient_id' => '17', 'doc_id' => '99'], $arguments);
    }

    public function testDocumentUploadAcceptsParentIdAlias(): void
    {
        $controller = self::reflectionController(DocumentController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'upload_action',
            ['referer_flag' => '1', 'parent_id' => '5', 'patient_id' => '17'],
        );

        $this->assertSame(['patient_id' => '17', 'category_id' => '5'], $arguments);
    }

    public function testActionNameLookupIsCaseInsensitive(): void
    {
        $controller = self::reflectionController(DocumentController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'VIEW_action',
            ['document_id' => '99', 'patient_id' => '17'],
        );

        $this->assertSame(['patient_id' => '17', 'doc_id' => '99'], $arguments);
    }

    public function testDocumentRetrieveMapsParametersByNameAndDropsExtras(): void
    {
        $controller = self::reflectionController(DocumentController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'retrieve_action',
            ['blahblah' => '123', 'document_id' => '99', 'patient_id' => '17', 'as_file' => 'false'],
        );

        $this->assertSame(
            ['patient_id' => '17', 'document_id' => '99', 'as_file' => 'false'],
            $arguments,
        );
    }

    public function testDocumentRetrieveAcceptsDocIdAlias(): void
    {
        $controller = self::reflectionController(DocumentController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'retrieve_action',
            ['doc_id' => '99', 'patient_id' => '17'],
        );

        $this->assertSame(['patient_id' => '17', 'document_id' => '99'], $arguments);
    }

    /**
     * @param array<string, string> $params
     */
    #[DataProvider('practiceSettingsActionProvider')]
    public function testPracticeSettingsForwardsSubActionAndExtraParams(string $method, array $params): void
    {
        $controller = self::reflectionController(PracticeSettingsController::class);

        $arguments = ControllerActionArguments::resolve($controller, $method, $params);

        $this->assertSame(
            ['arg' => 'edit', 'id' => '5', 'provider_id' => '7'],
            $arguments,
        );
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function practiceSettingsActionProvider(): array
    {
        $params = ['id' => '5', 'provider_id' => '7', 'sub_action' => 'edit'];

        return [
            'pharmacy' => ['pharmacy_action', $params],
            'insurance company' => ['insurance_company_action', $params],
            'insurance numbers' => ['insurance_numbers_action', $params],
            'document' => ['document_action', $params],
            'document category' => ['document_category_action', $params],
            'x12 partner' => ['x12_partner_action', $params],
            'hl7' => ['hl7_action', $params],
        ];
    }

    public function testExactParameterNameWinsOverAlias(): void
    {
        $controller = self::reflectionController(X12PartnerController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'edit_action',
            ['x12_partner_id' => '42', 'id' => '7'],
        );

        $this->assertSame(['id' => '7'], $arguments);
    }

    public function testX12PartnerAcceptsX12PartnerIdAlias(): void
    {
        $controller = self::reflectionController(X12PartnerController::class);

        $arguments = ControllerActionArguments::resolve(
            $controller,
            'edit_action',
            ['x12_partner_id' => '42'],
        );

        $this->assertSame(['id' => '42'], $arguments);
    }

    /**
     * @param class-string $className
     */
    private static function reflectionController(string $className): object
    {
        return (new \ReflectionClass($className))->newInstanceWithoutConstructor();
    }

    private static function recordingController(): RecordingController
    {
        return new RecordingController();
    }
}
