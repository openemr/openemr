<?php

/**
 * A new patient whose insurance cannot be stored is still created, and the user is told.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Patient;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class NewPatientInsuranceNoticeTest extends TestCase
{
    private const INSURANCE_NOTICE = 'Not all of the insurance information was saved.';
    private const ADDRESS_NOTICE = 'additional addresses were saved';

    /** @var array<mixed> */
    private array $savedServer = [];
    /** @var array<mixed> */
    private array $savedSession = [];
    private string $savedDirectory = '';
    private string $lastName = '';

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedDirectory = (string) getcwd();
        $this->lastName = 'Insurance' . bin2hex(random_bytes(6));
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedSession = $session->all();
        $session->set('authUser', 'admin');
        $session->set('authUserID', 1);
        CsrfUtils::setupCsrfKey($session);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS insurance_data');
        foreach ($this->patientIds() as $pid) {
            // A later patient can get the same pid, and would inherit this contact.
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM contact WHERE foreign_table_name = 'patient_data' AND foreign_id = ?",
                [$pid]
            );
            foreach (['insurance_data', 'history_data', 'employer_data', 'patient_data'] as $table) {
                QueryUtils::sqlStatementThrowException("DELETE FROM `$table` WHERE pid = ?", [$pid]);
            }
        }
        chdir($this->savedDirectory);
        $_SERVER = $this->savedServer;
        $_POST = [];
        SessionWrapperFactory::getInstance()->getActiveSession()->replace($this->savedSession);
        CurrentRequest::reset();
    }

    public function testSavesTheInsuranceWithoutANotice(): void
    {
        $page = $this->save();

        $pid = $this->assertPatientCreated($page);
        $this->assertStringNotContainsString(self::INSURANCE_NOTICE, $page);
        $this->assertSame(
            ['primary', 'secondary', 'tertiary'],
            QueryUtils::fetchTableColumn('SELECT type FROM insurance_data WHERE pid = ? ORDER BY type', 'type', [$pid])
        );
    }

    public function testSaysWhenTheInsuranceIsNotSaved(): void
    {
        $this->breakInsuranceTable();

        $page = $this->save();

        $this->assertPatientCreated($page);
        $this->assertSame(1, substr_count($page, self::INSURANCE_NOTICE), 'one notice for all the policies');
    }

    public function testKeepsTheNoticeAboutTheAddresses(): void
    {
        $this->breakInsuranceTable();

        // No contact address has this id, so the save refuses it.
        $page = $this->save(['form_additional_addresses' => [
            ['data_action' => 'UPDATE', 'contact_address_id' => '999999999', 'line_1' => '1 Main St'],
        ]]);

        $this->assertPatientCreated($page);
        $this->assertStringContainsString(self::ADDRESS_NOTICE, $page);
        $this->assertStringContainsString(self::INSURANCE_NOTICE, $page);
    }

    /**
     * Hide the real table from this connection, so that every insert fails.
     */
    private function breakInsuranceTable(): void
    {
        QueryUtils::sqlStatementThrowException('CREATE TEMPORARY TABLE insurance_data (id INT)');
    }

    private function assertPatientCreated(string $page): int
    {
        $pids = $this->patientIds();
        $this->assertCount(1, $pids, 'the patient is created once');
        $this->assertStringContainsString('set_pid=' . $pids[0], $page, 'the page opens the new chart');
        return $pids[0];
    }

    /**
     * @return list<int>
     */
    private function patientIds(): array
    {
        $pids = QueryUtils::fetchTableColumn('SELECT pid FROM patient_data WHERE lname = ?', 'pid', [$this->lastName]);
        return array_map(static fn(mixed $pid): int => is_numeric($pid) ? (int) $pid : 0, $pids);
    }

    /**
     * @param array<string, list<array<string, string>>> $fields
     */
    private function save(array $fields = []): string
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token_form' => CsrfUtils::collectCsrfToken($session),
            'form_fname' => 'New',
            'form_lname' => $this->lastName,
            'form_DOB' => '1950-01-02',
            'form_sex' => 'Male',
            'i1policy_number' => 'A1',
            ...$fields,
        ];
        CurrentRequest::reset();
        // The page finds its includes from its own directory and this variable.
        $srcdir = OEGlobalsBag::getInstance()->getString('srcdir');
        chdir(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/new');
        ob_start();
        try {
            require __DIR__ . '/../../../../interface/new/new_comprehensive_save.php';
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
