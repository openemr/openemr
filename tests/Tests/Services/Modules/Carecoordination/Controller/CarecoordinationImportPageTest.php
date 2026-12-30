<?php

/**
 * The C-CDA import page acts only for an administrator, and on a POST only with the page's form token.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Documents\Controller\DocumentsController;
use Documents\Plugin\Documents;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Stdlib\Parameters;
use Laminas\View\Model\ViewModel;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CarecoordinationImportPageTest extends TestCase
{
    private const SESSION_KEYS = ['authUser', 'authUserID', 'authProvider', 'csrf_private_key'];
    private const AMID = '7';
    private const DOCUMENT_ID = '9';

    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
        }
        $session->set('authUserID', 1);
        $session->set('authProvider', 'Default');
        CsrfUtils::setupCsrfKey($session);
    }

    protected function tearDown(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    /** @param array<string, string> $post */
    #[Test]
    #[DataProvider('listActions')]
    public function runsAnActionForAnAdministratorWithTheToken(array $post, int $charted, int $deleted): void
    {
        $table = $this->createMock(CarecoordinationTable::class);
        $table->method('fetch_cat_id')->willReturn([['id' => 13]]);
        $table->method('document_fetch')->willReturn([
            ['amid' => self::AMID, 'document_id' => self::DOCUMENT_ID, 'pat_name' => 'Fixture', 'matched_patient' => ''],
        ]);
        $table->expects($this->exactly($charted))->method('insert_patient')->with(self::AMID, self::DOCUMENT_ID)->willReturn(true);
        $table->expects($this->exactly($deleted))->method('deleteImportAuditData')->with(['audit_master_id' => self::AMID]);

        $result = $this->request('admin', $table, [...$post, 'csrf_token_form' => $this->token()]);

        $this->assertInstanceOf(ViewModel::class, $result);
    }

    /** @param array<string, string> $post */
    #[Test]
    #[DataProvider('posts')]
    public function changesNothingForAnotherUser(array $post): void
    {
        $this->assertRefused($this->request('test-fixture-nobody', $this->untouchedTable(), [...$post, 'csrf_token_form' => $this->token()]));
    }

    /** @param array<string, string> $post */
    #[Test]
    #[DataProvider('posts')]
    public function changesNothingWithoutTheToken(array $post): void
    {
        $this->assertRefused($this->request('admin', $this->untouchedTable(), $post));
    }

    /** @param array<string, string> $post */
    #[Test]
    #[DataProvider('posts')]
    public function changesNothingWithAnotherToken(array $post): void
    {
        $this->assertRefused($this->request('admin', $this->untouchedTable(), [...$post, 'csrf_token_form' => 'stale']));
    }

    #[Test]
    public function opensForAnAdministratorWithoutAToken(): void
    {
        $table = $this->createMock(CarecoordinationTable::class);
        $table->method('fetch_cat_id')->willReturn([['id' => 13]]);
        $table->expects($this->once())->method('document_fetch')->willReturn([]);

        $this->assertInstanceOf(ViewModel::class, $this->request('admin', $table));
    }

    #[Test]
    public function doesNotOpenForAnotherUser(): void
    {
        $this->assertRefused($this->request('test-fixture-nobody', $this->untouchedTable()));
    }

    /**
     * @return array<string, array{array<string, string>, int, int}> the posted fields, and how many documents are charted and deleted
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function listActions(): array
    {
        return [
            'add as new patient' => [['action' => 'add_new_patient', 'am_id' => self::AMID, 'document_id' => self::DOCUMENT_ID], 1, 0],
            'chart pending' => [['chart_all_imports' => 'true'], 1, 0],
            'undo all' => [['delete_all_imports' => 'true'], 0, 1],
        ];
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function posts(): array
    {
        return [
            ...array_map(static fn(array $case): array => [$case[0]], self::listActions()),
            'upload' => [['upload' => '1', 'patient_id' => '00', 'document_category' => '13']],
            'refresh' => [[]],
        ];
    }

    private function untouchedTable(): CarecoordinationTable
    {
        $table = $this->createMock(CarecoordinationTable::class);
        $table->expects($this->never())->method($this->anything());
        return $table;
    }

    /**
     * Sends the page a POST with these fields, or a GET if there are none to send.
     *
     * @param ?array<string, string> $post
     */
    private function request(string $user, CarecoordinationTable $table, ?array $post = null): ViewModel|Response
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $user);
        $documentsController = $this->createMock(DocumentsController::class);
        $documentsController->expects($this->never())->method('uploadAction');
        $controller = new CarecoordinationController($table, $documentsController);
        // The page also imports the documents that wait. Here there are none.
        $controller->getPluginManager()->setService('Documents', new class extends Documents {
            public static function fetchXmlDocuments(): array
            {
                return [];
            }
        });
        if ($post !== null) {
            $controller->getRequest()->setMethod(Request::METHOD_POST);
            $controller->getRequest()->setPost(new Parameters($post));
        }
        return $controller->uploadAction();
    }

    private function assertRefused(ViewModel|Response $result): void
    {
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(Response::STATUS_CODE_403, $result->getStatusCode());
    }

    private function token(): string
    {
        return CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession());
    }
}
