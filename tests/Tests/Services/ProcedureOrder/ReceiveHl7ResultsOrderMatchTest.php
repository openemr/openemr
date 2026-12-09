<?php

/**
 * Integration tests for how a results-only lab file finds the order it belongs to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A results-only lab sends its own accession number, which the receiver stores in
 * procedure_order.control_id. Labs recycle accession numbers, so a later result for
 * a different patient can carry the same number as an existing order.
 */
class ReceiveHl7ResultsOrderMatchTest extends TestCase
{
    /** Marker on the procedure_providers row this test owns. */
    private const string LAB_MARKER = 'test-fixture-receive-hl7-order-match';

    /** Numeric: the receiver keys on OBR-2 only when it casts to a nonzero integer, else on OBR-3. */
    private const string ACCESSION = '4410023';

    private const string LAST_NAME = 'Hlsevenrecycle';

    private int $labId = 0;

    private int $firstPatientId = 0;

    private int $secondPatientId = 0;

    private int $existingOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();
        require_once $projectDir . '/interface/orders/receive_hl7_results.inc.php';
    }

    protected function setUp(): void
    {
        $this->labId = QueryUtils::sqlInsert(
            'INSERT INTO procedure_providers SET name = ?, direction = ?',
            [self::LAB_MARKER, 'R']
        );
        $this->firstPatientId = $this->insertPatient('Firstaccession', '1970-01-01', 'Male');
        $this->secondPatientId = $this->insertPatient('Secondaccession', '1980-02-02', 'Female');
        $this->existingOrderId = QueryUtils::sqlInsert(
            'INSERT INTO procedure_order SET patient_id = ?, lab_id = ?, control_id = ?, date_ordered = ?',
            [$this->firstPatientId, $this->labId, self::ACCESSION, '2026-11-01 09:00:00']
        );
    }

    protected function tearDown(): void
    {
        $pids = [$this->firstPatientId, $this->secondPatientId];
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE res FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON rep.procedure_report_id = res.procedure_report_id
            JOIN procedure_order AS po ON po.procedure_order_id = rep.procedure_order_id
            WHERE po.patient_id IN (?, ?)
            SQL,
            $pids
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE rep FROM procedure_report AS rep
            JOIN procedure_order AS po ON po.procedure_order_id = rep.procedure_order_id
            WHERE po.patient_id IN (?, ?)
            SQL,
            $pids
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE pc FROM procedure_order_code AS pc
            JOIN procedure_order AS po ON po.procedure_order_id = pc.procedure_order_id
            WHERE po.patient_id IN (?, ?)
            SQL,
            $pids
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_order WHERE patient_id IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM pnotes WHERE pid IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_providers WHERE name = ?', [self::LAB_MARKER]);
    }

    #[Test]
    public function recycledAccessionForAnotherPatientDoesNotReuseTheirOrder(): void
    {
        $this->receive($this->message('Secondaccession', '19800202', 'F', '95'));

        $this->assertSame(
            [],
            $this->reportResults($this->existingOrderId),
            'The order for the first patient must not receive the result for the second'
        );

        $secondPatientOrders = $this->orderIdsFor($this->secondPatientId);
        $this->assertCount(1, $secondPatientOrders, 'The result should file on a new order for the second patient');
        $this->assertSame(['95'], $this->reportResults($secondPatientOrders[0]));
    }

    #[Test]
    public function accessionForTheSamePatientReusesTheirOrder(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110'));

        $this->assertSame([$this->existingOrderId], $this->orderIdsFor($this->firstPatientId));
        $this->assertSame(['110'], $this->reportResults($this->existingOrderId));
    }

    private function receive(string $hl7): void
    {
        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'R');
        $this->assertFalse($response['needmatch'], 'The patient in PID should match exactly one test patient');
        $this->assertArrayNotHasKey('fatal', $response, 'Receiving the message should not fail');
    }

    private function message(string $firstName, string $dob, string $sex, string $glucose): string
    {
        $segments = [
            self::segment('MSH', [2 => 'LAB', 3 => 'LABFAC', 4 => 'EMR', 5 => 'CLINIC', 6 => '20261201120000', 8 => 'ORU^R01', 9 => 'MSG0001', 10 => 'P', 11 => '2.3'], 1),
            self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^' . $firstName, 7 => $dob, 8 => $sex], 20),
            self::segment('OBR', [1 => '1', 2 => self::ACCESSION, 3 => 'FILL-0001', 4 => '80053^Comprehensive Metabolic Panel', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30),
            self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => $glucose, 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25),
        ];
        return implode(chr(13), $segments) . chr(13);
    }

    /**
     * Build a segment with every field up to $lastField present, so the receiver
     * never reads past the end of it. MSH counts its field separator as field 1,
     * so its encoding characters sit at index 1.
     *
     * @param array<int, string> $fields
     */
    private static function segment(string $id, array $fields, int $lastField): string
    {
        if ($id === 'MSH') {
            $fields[1] = '^~\\&';
            $lastField = max(array_keys($fields));
        }
        $row = [$id];
        for ($i = 1; $i <= $lastField; $i++) {
            $row[] = $fields[$i] ?? '';
        }
        return implode('|', $row);
    }

    private function insertPatient(string $firstName, string $dob, string $sex): int
    {
        $pid = QueryUtils::fetchSingleValue('SELECT IFNULL(MAX(pid), 0) + 1 AS pid FROM patient_data', 'pid');
        $this->assertIsNumeric($pid);
        $pid = (int) $pid;
        QueryUtils::sqlInsert(
            'INSERT INTO patient_data SET pid = ?, pubpid = ?, fname = ?, lname = ?, DOB = ?, sex = ?',
            [$pid, 'hl7-recycle-' . $pid, $firstName, self::LAST_NAME, $dob, $sex]
        );
        return $pid;
    }

    /**
     * @return list<int>
     */
    private function orderIdsFor(int $pid): array
    {
        $ids = QueryUtils::fetchTableColumn(
            'SELECT procedure_order_id FROM procedure_order WHERE patient_id = ? ORDER BY procedure_order_id',
            'procedure_order_id',
            [$pid]
        );
        $orderIds = [];
        foreach ($ids as $id) {
            $this->assertIsNumeric($id);
            $orderIds[] = (int) $id;
        }
        return $orderIds;
    }

    /**
     * @return list<string>
     */
    private function reportResults(int $orderId): array
    {
        $results = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT res.result FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON rep.procedure_report_id = res.procedure_report_id
            WHERE rep.procedure_order_id = ?
            ORDER BY res.procedure_result_id
            SQL,
            'result',
            [$orderId]
        );
        $this->assertContainsOnlyString($results);
        return $results;
    }
}
