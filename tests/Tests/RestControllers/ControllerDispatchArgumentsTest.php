<?php

/**
 * Tests that Controller::dispatch() hands query parameters to real controller
 * actions by name, directly and through PracticeSettingsController.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\RestControllers;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Controller;
use OpenEMR\Core\ControllerActionArguments;
use OpenEMR\Documents\Categories\DocumentCategoryController;
use OpenEMR\Rx\PrescriptionController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ControllerDispatchArgumentsTest extends TestCase
{
    private const PARTNER_ID = 987655;
    private const PARTNER_NAME = 'Dispatch Arguments Partner';

    private mixed $previousAuthUser = null;
    private mixed $previousQueryString = null;

    /** @var array<mixed> */
    private array $previousPost = [];

    protected function setUp(): void
    {
        // dispatch() checks the controller's ACL as the session user.
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->previousAuthUser = $session->get('authUser');
        $session->set('authUser', 'admin');

        // The controllers build their form actions from the query string.
        $this->previousQueryString = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = '';
        $this->previousPost = $_POST;

        QueryUtils::sqlStatementThrowException(
            'INSERT INTO x12_partners (id, name) VALUES (?, ?)',
            [self::PARTNER_ID, self::PARTNER_NAME]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::PARTNER_ID]);

        $_POST = $this->previousPost;
        if ($this->previousQueryString === null) {
            unset($_SERVER['QUERY_STRING']);
        } else {
            $_SERVER['QUERY_STRING'] = $this->previousQueryString;
        }
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->previousAuthUser);
    }

    /**
     * @param array<string, string> $params
     */
    #[DataProvider('partnerEditProvider')]
    public function testActionReceivesItsParameterByName(array $params): void
    {
        $html = (new Controller())->dispatch($params);

        $this->assertStringContainsString('value="' . self::PARTNER_NAME . '"', $html);
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function partnerEditProvider(): array
    {
        $id = (string) self::PARTNER_ID;

        return [
            'an extra parameter comes first' => [
                ['extra' => 'x', 'id' => $id, 'controller' => 'x12_partner', 'action' => 'edit'],
            ],
            'practice settings forwards the parameters by name' => [
                ['controller' => 'practice_settings', 'action' => 'x12_partner', 'extra' => 'x', 'x12_partner_id' => $id, 'sub_action' => 'edit'],
            ],
        ];
    }

    /**
     * The isolated suite cannot load these controllers, which include library
     * files through the fileroot global.
     *
     * @param class-string $className
     * @param array<string, string> $params
     * @param array<string, string> $expected
     */
    #[DataProvider('legacyAliasProvider')]
    public function testLegacyNamesReachTheirParameters(string $className, string $method, array $params, array $expected): void
    {
        require_once dirname(__DIR__, 3) . '/controllers/C_DocumentCategory.class.php';
        require_once dirname(__DIR__, 3) . '/controllers/C_Prescription.class.php';
        $controller = (new \ReflectionClass($className))->newInstanceWithoutConstructor();

        $this->assertSame($expected, ControllerActionArguments::resolve($controller, $method, $params));
    }

    /**
     * @return array<string, array{class-string, string, array<string, string>, array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function legacyAliasProvider(): array
    {
        return [
            'add category' => [DocumentCategoryController::class, 'add_node_action', ['parent_id' => '5'], ['parent_is' => '5']],
            'edit category' => [DocumentCategoryController::class, 'edit_node_action', ['parent_id' => '5'], ['parent_is' => '5']],
            'delete category' => [DocumentCategoryController::class, 'delete_node_action_process', ['parent_id' => '5'], ['id' => '5']],
            'edit prescription' => [PrescriptionController::class, 'edit_action', ['pid' => '17', 'id' => '3'], ['id' => '3', 'patient_id' => '17']],
            'list prescriptions' => [PrescriptionController::class, 'list_action', ['pid' => '17'], ['id' => '17']],
            'block prescriptions' => [PrescriptionController::class, 'block_action', ['pid' => '17'], ['id' => '17']],
        ];
    }

    public function testMissingActionArgumentIsRejectedBeforeTheProcessMethodRuns(): void
    {
        $_POST = ['process' => 'true', 'searchstring' => 'nobody'];

        try {
            (new Controller())->dispatch(['controller' => 'patient_finder', 'action' => 'find', 'form_id' => 'a']);
            $this->fail('dispatch() must reject a request without form_name');
        } catch (BadRequestHttpException $e) {
            $this->assertSame("Missing required parameter 'form_name'", $e->getMessage());
        }

        // find_action_process() clears this flag when it runs.
        $this->assertSame('true', $_POST['process']);
    }
}
