<?php

/**
 * Removing a row from the C-CDA import list answers JSON, not a view that does not exist.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Documents\Controller\DocumentsController;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CarecoordinationDeleteAuditTest extends TestCase
{
    private const SESSION_VALUES = ['authUser' => 'admin', 'authUserID' => 1, 'authProvider' => 'Default'];

    /** @var array<string, mixed> */
    private array $savedSession = [];

    private int $amid = 0;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
        }
        foreach (self::SESSION_VALUES as $key => $value) {
            $session->set($key, $value);
        }
        CsrfUtils::setupCsrfKey($session);
    }

    protected function tearDown(): void
    {
        CurrentRequest::reset();
        if ($this->amid > 0) {
            // The table is mocked, so the staged row is still there to remove.
            QueryUtils::sqlStatementThrowException('DELETE FROM audit_master WHERE id = ?', [$this->amid]);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    #[Test]
    public function deletesTheRecordAndAnswersJson(): void
    {
        // A staged import no patient has yet, as the import list shows it.
        $this->amid = (int) QueryUtils::sqlInsert(
            'INSERT INTO audit_master '
            . 'SET pid = 0, user_id = 0, approval_status = 1, '
            . "modified_time = NOW(), ip_address = '', type = 12, "
            . 'is_qrda_document = 0, is_unstructured_document = 0'
        );
        $table = $this->createMock(CarecoordinationTable::class);
        $table->expects($this->once())->method('deleteImportAuditData')->with(['audit_master_id' => $this->amid]);
        // Nothing feeds a view any more, so the list queries must not run.
        $table->expects($this->never())->method('fetch_cat_id');
        $table->expects($this->never())->method('document_fetch');

        $result = $this->deleteAudit($table, (string) $this->amid);

        $this->assertSame(Response::STATUS_CODE_200, $result->getStatusCode());
        $this->assertSame('application/json', $result->getHeaders()->toArray()['Content-Type'] ?? null);
        $this->assertSame('{"deleted":true}', $result->getContent());
    }

    /** @param ?string $amId */
    #[Test]
    #[DataProvider('unusableIds')]
    public function deletesNothingWithoutAUsableId(?string $amId): void
    {
        $table = $this->createMock(CarecoordinationTable::class);
        $table->expects($this->never())->method($this->anything());

        $result = $this->deleteAudit($table, $amId);

        $this->assertSame(Response::STATUS_CODE_400, $result->getStatusCode());
        $this->assertSame('{"deleted":false}', $result->getContent());
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableIds(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'zero' => ['0'],
            'not a number' => ['fixture'],
        ];
    }

    /**
     * Posts to deleteAudit as the import list's script does.
     */
    private function deleteAudit(CarecoordinationTable $table, ?string $amId): Response
    {
        $post = ['csrf_token_form' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession())];
        if ($amId !== null) {
            $post['am_id'] = $amId;
        }
        CurrentRequest::set(new HttpRestRequest([], $post, [], [], [], ['REQUEST_METHOD' => 'POST']));
        $controller = new CarecoordinationController($table, $this->createMock(DocumentsController::class));
        $controller->getRequest()->setMethod(Request::METHOD_POST);
        $controller->getRequest()->setPost(new Parameters($post));
        return $controller->deleteAuditAction();
    }
}
