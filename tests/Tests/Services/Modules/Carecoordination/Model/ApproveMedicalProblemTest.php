<?php

/**
 * Approving problems from a reviewed C-CDA import keeps their subtype.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Carecoordination\Model;

use Application\Listener\Listener;
use Carecoordination\Model\CarecoordinationTable;
use DOMDocument;
use Laminas\Escaper\Escaper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\Cda\CdaTemplateImportDispose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApproveMedicalProblemTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../../../../interface/modules/zend_modules/module/Carecoordination/view/carecoordination/carecoordination/revandapprove.phtml';

    private int $pid = 0;
    private int $amid = 0;
    private int $documentId = 0;
    private bool $addedCsrfKey = false;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->addedCsrfKey = !$session->has('csrf_private_key');
        if ($this->addedCsrfKey) {
            CsrfUtils::setupCsrfKey($session);
        }
        $next = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS next_pid FROM patient_data', 'next_pid');
        $this->assertIsNumeric($next);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, uuid, fname, lname, `date`) VALUES (?, ?, 'test-fixture-problem', 'test-fixture-problem', NOW())",
            [(int) $next, random_bytes(16)]
        );
        $this->pid = (int) $next;
        QueryUtils::sqlInsert("INSERT INTO form_encounter (pid, encounter, `date`) VALUES (?, ?, '2026-01-15 10:00:00')", [$this->pid, $this->pid]);
        $this->amid = QueryUtils::sqlInsert("INSERT INTO audit_master SET pid = 0, approval_status = 1, ip_address = '', type = 12");
        $documentId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO documents SET id = ?, revision = NOW(), foreign_id = 0, audit_master_id = ?, audit_master_approval_status = 1',
            [$documentId, $this->amid]
        );
        $this->documentId = $documentId;
    }

    protected function tearDown(): void
    {
        if ($this->pid > 0) {
            foreach (['lists', 'amc_misc_data', 'form_encounter', 'patient_data'] as $table) {
                QueryUtils::sqlStatementThrowException("DELETE FROM $table WHERE pid = ?", [$this->pid]);
            }
        }
        if ($this->amid > 0) {
            QueryUtils::sqlStatementThrowException('DELETE FROM audit_details WHERE audit_master_id = ?', [$this->amid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM audit_master WHERE id = ?', [$this->amid]);
        }
        if ($this->documentId > 0) {
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$this->documentId]);
        }
        if ($this->addedCsrfKey) {
            SessionWrapperFactory::getInstance()->getActiveSession()->remove('csrf_private_key');
        }
    }

    /** @return array<string, array{string}> */
    public static function stagedSubtypes(): array
    {
        return ['diagnosis' => ['diagnosis'], 'concern' => ['concern']];
    }

    #[DataProvider('stagedSubtypes')]
    public function testApprovedProblemKeepsItsStagedSubtype(string $subtype): void
    {
        $staged = [
            'subtype' => $subtype,
            'list_code' => 'SNOMED-CT:59621000',
            'list_code_text' => 'Essential hypertension',
            'type' => 'medical_problem',
            'extension' => 'fixture-1',
            'root' => '2.16.840.1.113883.19',
            'begdate' => '20260115',
            'enddate' => '',
            'observation' => '55561003',
            'observation_text' => 'Status quo',
            'status' => 'Active',
            'modified_time' => '20260115',
        ];
        foreach ($staged as $field => $value) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO audit_details (table_name, field_name, field_value, audit_master_id, entry_identification) VALUES ('lists1', ?, ?, ?, '1')",
                [$field, $value, $this->amid]
            );
        }

        $fields = $this->problemFields($this->render());
        $this->assertSame(['fixture-1'], $fields['lists1-extension'] ?? null);

        $this->assertSame($subtype, $this->approve($fields));
    }

    public function testProblemPostedWithoutASubtypeIsStillAdded(): void
    {
        $this->assertSame('', $this->approve($this->postedFields()));
    }

    public function testSubtypeTheParserNeverWritesIsNotStored(): void
    {
        $this->assertSame('', $this->approve($this->postedFields() + ['lists1-subtype' => ['assessment']]));
    }

    public function testDirectImportOfAProblemStagedWithoutASubtype(): void
    {
        $problem = [
            'extension' => 'fixture-1',
            'begdate' => '20260115',
            'enddate' => '',
            'list_code' => 'SNOMED-CT:59621000',
            'list_code_text' => 'Essential hypertension',
            'observation_text' => 'Status quo',
        ];
        (new CdaTemplateImportDispose())->InsertMedicalProblem([$problem], $this->pid, new CarecoordinationTable(), 0);

        $this->assertSame('', $this->storedSubtype());
    }

    /** @return array<string, list<string>> */
    private function postedFields(): array
    {
        return [
            'lists1-title' => ['Essential hypertension'],
            'lists1-begdate' => ['15/01/2026'],
            'lists1-diagnosis' => ['SNOMED-CT:59621000'],
            'lists1-enddate' => [''],
            'lists1-activity' => ['Active'],
            'lists1-extension' => ['fixture-1'],
            'lists1-root' => ['2.16.840.1.113883.19'],
            'lists1-observation_text' => ['Status quo'],
            'lists1-observation' => ['55561003'],
        ];
    }

    /** @param array<string, list<string>> $fields */
    private function approve(array $fields): mixed
    {
        $data = $fields + [
            'amid' => $this->amid,
            'pid' => $this->pid,
            'document_id' => $this->documentId,
            'lists1-sel' => ['insert'],
            'problem3check' => '0',
        ];
        $this->assertTrue(QueryUtils::inOuterTransaction(static fn(): bool => (new CarecoordinationTable())->insertApprovedData($data)));

        return $this->storedSubtype();
    }

    private function storedSubtype(): mixed
    {
        $rows = QueryUtils::fetchRecords("SELECT title, subtype FROM lists WHERE pid = ? AND type = 'medical_problem'", [$this->pid]);
        $this->assertCount(1, $rows);
        return $rows[0]['subtype'];
    }

    /** @return array<string, list<string>> */
    private function problemFields(string $html): array
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        $fields = [];
        foreach ($document->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if (str_starts_with($name, 'lists1-') && str_ends_with($name, '[]')) {
                $fields[substr($name, 0, -2)][] = $input->getAttribute('value');
            }
        }
        return $fields;
    }

    private function render(): string
    {
        $table = new CarecoordinationTable();
        $variables = [
            'carecoordinationTable' => $table,
            'commonplugin' => null,
            'listenerObject' => new Listener(),
            'social_history' => [],
            'social_history_audit' => ['social_history' => []],
            'tobacco' => [],
            'amid' => $this->amid,
            'pid' => $this->pid,
            'document_id' => $this->documentId,
            'documentationOf' => '',
            'demographics_old' => [[]],
        ];
        foreach (['demographics', 'problems', 'allergies', 'medications', 'immunizations', 'lab_results', 'vitals', 'encounter', 'procedure', 'care_plan', 'functional_cognitive_status', 'referral', 'discharge_summary', 'gender_list', 'country_list', 'marital_status_list', 'religion_list', 'race_list', 'ethnicity_list', 'state_list'] as $name) {
            $variables[$name] = [];
        }
        $audits = [
            'problems_audit' => 'lists1',
            'allergies_audit' => 'lists2',
            'medications_audit' => 'lists3',
            'immunizations_audit' => 'immunization',
            'lab_results_audit' => 'procedure_result',
            'vitals_audit' => 'vital_sign',
            'encounter_audit' => 'encounter',
            'procedure_audit' => 'procedure',
            'care_plan_audit' => 'care_plan',
            'functional_cognitive_status_audit' => 'functional_cognitive_status',
            'referral_audit' => 'referral',
            'discharge_medication_audit' => 'discharge_medication',
            'discharge_summary_audit' => 'discharge_summary',
        ];
        foreach ($audits as $name => $tableName) {
            $variables[$name] = [$tableName => []];
        }
        $variables['problems_audit'] = $table->createAuditArray($this->amid, 'lists1');

        $view = new readonly class ($variables) {
            /** @param array<string, mixed> $variables */
            public function __construct(private array $variables)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->variables[$name] ?? null;
            }

            public function escapeHtml(mixed $value): string
            {
                return (new Escaper('utf-8'))->escapeHtml(is_scalar($value) ? (string) $value : '');
            }

            public function basePath(): string
            {
                return '/interface/modules/zend_modules/public';
            }

            public function render(string $template): string
            {
                ob_start();
                try {
                    include $template;
                } finally {
                    $html = ob_get_clean();
                }
                return is_string($html) ? $html : '';
            }
        };

        // Sections of the template this test leaves empty warn about missing keys.
        set_error_handler(static fn(): bool => true);
        try {
            return $view->render(self::TEMPLATE);
        } finally {
            restore_error_handler();
        }
    }
}
