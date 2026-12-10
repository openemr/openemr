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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A results-only lab sends its own accession number, which the receiver stores in
 * procedure_order.control_id. Labs recycle accession numbers, so a later result for
 * a different patient can carry the same number as an existing order.
 *
 * The test patients are addressed by pubpid and last name rather than by pid, so
 * no database id has to be read back and converted.
 */
class ReceiveHl7ResultsOrderMatchTest extends TestCase
{
    /** Marker on the procedure_providers row this test owns. */
    private const string LAB_MARKER = 'test-fixture-receive-hl7-order-match';

    /** A numeric placer order number (OBR-2), which every release has keyed orders on. */
    private const string ACCESSION = '4410023';

    /** The filler ID (OBR-3) sent with the first report on an order. */
    private const string FIRST_FILLER = 'FILL-0001';

    /** A placer number that earlier releases ignored because it does not cast to an integer. */
    private const string ALPHANUMERIC_PLACER = 'ACC123';

    /** Shared by both test patients, and by no other row, so tearDown can find them. */
    private const string LAST_NAME = 'Hlsevenrecycle';

    private const string FIRST_PUBPID = 'hl7-recycle-first';

    private const string SECOND_PUBPID = 'hl7-recycle-second';

    private int $labId = 0;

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
        $this->insertPatient(self::FIRST_PUBPID, 'Firstaccession', '1970-01-01', 'Male');
        $this->insertPatient(self::SECOND_PUBPID, 'Secondaccession', '1980-02-02', 'Female');
        $this->existingOrderId = $this->insertOrder(self::FIRST_PUBPID, self::ACCESSION);
    }

    protected function tearDown(): void
    {
        $byLastName = [self::LAST_NAME];
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE res FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            JOIN procedure_order AS po ON rep.procedure_order_id = po.procedure_order_id
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.lname = ?
            SQL,
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE rep FROM procedure_report AS rep
            JOIN procedure_order AS po ON rep.procedure_order_id = po.procedure_order_id
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.lname = ?
            SQL,
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE pc FROM procedure_order_code AS pc
            JOIN procedure_order AS po ON pc.procedure_order_id = po.procedure_order_id
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.lname = ?
            SQL,
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE po FROM procedure_order AS po JOIN patient_data AS pd ON po.patient_id = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE f FROM forms AS f JOIN patient_data AS pd ON f.pid = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE fe FROM form_encounter AS fe JOIN patient_data AS pd ON fe.pid = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE pn FROM pnotes AS pn JOIN patient_data AS pd ON pn.pid = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE lname = ?', $byLastName);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_providers WHERE name = ?', [self::LAB_MARKER]);
    }

    #[Test]
    public function recycledAccessionForAnotherPatientDoesNotReuseTheirOrder(): void
    {
        $messages = $this->receive($this->message('Secondaccession', '19800202', 'F', '95'));

        $this->assertSame(
            [],
            $this->resultsOnOrder($this->existingOrderId),
            'The order for the first patient must not receive the result for the second'
        );
        $this->assertSame(1, $this->orderCount(self::SECOND_PUBPID), 'The result should file on a new order');
        $this->assertSame(['95'], $this->resultsForPatient(self::SECOND_PUBPID));
        $notice = 'An order for another patient has the same lab order ID: ' . self::ACCESSION;
        $this->assertContains('>' . $notice, $messages, 'The import output should flag the other order');
        $this->assertSame(1, $this->noteCountContaining(self::SECOND_PUBPID, $notice), 'The lab notice should flag it too');
    }

    #[Test]
    public function accessionForTheSamePatientReusesTheirOrder(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110'));

        $this->assertSame(1, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110'], $this->resultsOnOrder($this->existingOrderId));
    }

    #[Test]
    public function alphanumericPlacerNumberReusesTheOrderKeyedOnIt(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, self::ALPHANUMERIC_PLACER);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER));

        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110'], $this->resultsOnOrder($orderId));
    }

    #[Test]
    public function placerNumberWithANumericStartNeverReachesTheLegacyLookup(): void
    {
        $placer = '1234567890-CTHEAD';
        $orderId = $this->insertOrder(self::FIRST_PUBPID, $placer, self::FIRST_FILLER);
        // The legacy lookup would prefer this newer order keyed on the same OBR-3.
        $legacyOrderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, self::FIRST_FILLER);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', $placer));

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110'], $this->resultsOnOrder($orderId));
        $this->assertSame([], $this->resultsOnOrder($legacyOrderId));
        $this->assertSame(self::FIRST_FILLER, $this->controlId($legacyOrderId));
    }

    #[Test]
    #[DataProvider('placeholderPlacerProvider')]
    public function placeholderPlacerNumberDoesNotKeyTheOrder(string $placeholder): void
    {
        $placeholderOrderId = $this->insertOrder(self::FIRST_PUBPID, $placeholder);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', $placeholder));

        $this->assertSame([], $this->resultsOnOrder($placeholderOrderId), 'A placeholder must not match an order');
        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The result should file on a new order');
        $this->assertSame(1, $this->orderCountKeyedOn(self::FIRST_PUBPID, self::FIRST_FILLER), 'The new order should be keyed on OBR-3');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function placeholderPlacerProvider(): array
    {
        return [
            'zero' => ['0'],
            'zeros' => ['0000'],
            'namespace only' => ['^LAB'],
        ];
    }

    #[Test]
    public function orderKeyedOnFillerIdIsRekeyedToThePlacerNumber(): void
    {
        // Earlier releases keyed this order on OBR-3 because its OBR-2 is not numeric.
        $orderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, self::FIRST_FILLER);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER));
        $this->receive($this->message('Firstaccession', '19700101', 'M', '112', self::ALPHANUMERIC_PLACER, 'FILL-0002'));

        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110', '112'], $this->resultsOnOrder($orderId));
        $this->assertSame(self::ALPHANUMERIC_PLACER, $this->controlId($orderId));
    }

    #[Test]
    public function dryRunDoesNotRekeyTheOrder(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, self::FIRST_FILLER);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER), true);

        $this->assertSame(self::FIRST_FILLER, $this->controlId($orderId));
    }

    #[Test]
    public function correctionForAnOrderKeyedOnFillerIdFindsThatOrder(): void
    {
        $legacyOrderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, self::FIRST_FILLER);
        // A later report for the same placer number created its own order before the correction arrived.
        $newerOrderId = $this->insertOrder(self::FIRST_PUBPID, self::ALPHANUMERIC_PLACER, 'FILL-0002');

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER));
        // A second correction arrives after the first one rekeyed the legacy order.
        $this->receive($this->message('Firstaccession', '19700101', 'M', '111', self::ALPHANUMERIC_PLACER));

        $this->assertSame(['110', '111'], $this->resultsOnOrder($legacyOrderId));
        $this->assertSame([], $this->resultsOnOrder($newerOrderId));
    }

    #[Test]
    public function fullFillerIdMatchWinsOverASharedTruncatedPrefix(): void
    {
        $fillerB = 'FILL-0001-2026-12-01-B';
        $fillerA = 'FILL-0001-2026-12-01-A';
        $orderB = $this->insertOrder(self::FIRST_PUBPID, $fillerB, substr($fillerB, 0, 20));
        // The newer order A shares B's first 20 characters and was already rekeyed.
        $orderA = $this->insertOrder(self::FIRST_PUBPID, self::ALPHANUMERIC_PLACER, substr($fillerA, 0, 20));

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER, $fillerB));

        $this->assertSame(['110'], $this->resultsOnOrder($orderB));
        $this->assertSame([], $this->resultsOnOrder($orderA));
    }

    #[Test]
    public function reportWithoutPlacerNumberFindsARekeyedOrder(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, self::FIRST_FILLER);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER));
        $this->receive($this->message('Firstaccession', '19700101', 'M', '111', ''));

        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110', '111'], $this->resultsOnOrder($orderId));
    }

    #[Test]
    public function reportWithoutPlacerNumberDoesNotMatchAnotherFillerSharingItsPrefix(): void
    {
        $fillerA = 'FILL-0001-2026-12-01-A';
        $orderA = $this->insertOrder(self::FIRST_PUBPID, $fillerA, substr($fillerA, 0, 20));

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '', 'FILL-0001-2026-12-01-B'));

        $this->assertSame([], $this->resultsOnOrder($orderA));
        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The result should file on a new order');
    }

    #[Test]
    public function orderKeyedOnALongFillerIdIsFoundThroughItsTruncatedExternalId(): void
    {
        $longFiller = 'FILL-0001-2026-12-01-LAB';
        // external_id holds 20 characters, so earlier releases stored the filler ID cut short.
        $orderId = $this->insertOrder(self::FIRST_PUBPID, $longFiller, substr($longFiller, 0, 20));

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER, $longFiller));

        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
        $this->assertSame(['110'], $this->resultsOnOrder($orderId));
        $this->assertSame(self::ALPHANUMERIC_PLACER, $this->controlId($orderId));
    }

    #[Test]
    public function fillerIdMatchingAnotherOrdersPlacerNumberDoesNotRekeyIt(): void
    {
        // This order is keyed on its own placer number, which happens to equal this report's OBR-3.
        $otherOrderId = $this->insertOrder(self::FIRST_PUBPID, self::FIRST_FILLER, 'FILL-9999');

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', self::ALPHANUMERIC_PLACER));

        $this->assertSame([], $this->resultsOnOrder($otherOrderId));
        $this->assertSame(self::FIRST_FILLER, $this->controlId($otherOrderId));
        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The result should file on a new order');
    }

    /**
     * @return list<string> the non-fatal messages the receiver logged
     */
    private function receive(string $hl7, bool $dryRun = false): array
    {
        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'R', $dryRun);
        $this->assertFalse($response['needmatch'], 'The patient in PID should match exactly one test patient');
        $this->assertArrayNotHasKey('fatal', $response, 'Receiving the message should not fail');
        $messages = $response['mssgs'];
        $this->assertIsList($messages);
        $this->assertContainsOnlyString($messages);
        return $messages;
    }

    private function noteCountContaining(string $pubpid, string $text): int
    {
        return count(QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT pn.id FROM pnotes AS pn
            JOIN patient_data AS pd ON pn.pid = pd.pid
            WHERE pd.pubpid = ? AND LOCATE(?, pn.body) > 0
            SQL,
            'id',
            [$pubpid, $text]
        ));
    }

    private function message(
        string $firstName,
        string $dob,
        string $sex,
        string $glucose,
        string $placer = self::ACCESSION,
        string $filler = self::FIRST_FILLER,
    ): string {
        $segments = [
            self::segment('MSH', [2 => 'LAB', 3 => 'LABFAC', 4 => 'EMR', 5 => 'CLINIC', 6 => '20261201120000', 8 => 'ORU^R01', 9 => 'MSG0001', 10 => 'P', 11 => '2.3'], 1),
            self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^' . $firstName, 7 => $dob, 8 => $sex], 20),
            self::segment('OBR', [1 => '1', 2 => $placer, 3 => $filler, 4 => '80053^Comprehensive Metabolic Panel', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30),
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

    private function insertPatient(string $pubpid, string $firstName, string $dob, string $sex): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex)
            SELECT
                IFNULL(MAX(pid), 0) + 1,
                ?,
                ?,
                ?,
                ?,
                ?
            FROM patient_data
            SQL,
            [$pubpid, $firstName, self::LAST_NAME, $dob, $sex]
        );
    }

    private function insertOrder(string $pubpid, string $controlId, ?string $externalId = null): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO procedure_order (
                patient_id, lab_id, control_id, external_id, date_ordered
            )
            SELECT
                pid,
                ?,
                ?,
                ?,
                ?
            FROM patient_data
            WHERE pubpid = ?
            SQL,
            [$this->labId, $controlId, $externalId, '2026-11-01 09:00:00', $pubpid]
        );
    }

    private function controlId(int $orderId): string
    {
        $controlId = QueryUtils::fetchSingleValue(
            'SELECT control_id FROM procedure_order WHERE procedure_order_id = ?',
            'control_id',
            [$orderId]
        );
        $this->assertIsString($controlId);
        return $controlId;
    }

    private function orderCountKeyedOn(string $pubpid, string $controlId): int
    {
        return count(QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT po.procedure_order_id FROM procedure_order AS po
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.pubpid = ? AND po.control_id = ?
            SQL,
            'procedure_order_id',
            [$pubpid, $controlId]
        ));
    }

    private function orderCount(string $pubpid): int
    {
        return count(QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT po.procedure_order_id FROM procedure_order AS po
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.pubpid = ?
            SQL,
            'procedure_order_id',
            [$pubpid]
        ));
    }

    /**
     * @return list<string>
     */
    private function resultsOnOrder(int $orderId): array
    {
        $results = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT res.result FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            WHERE rep.procedure_order_id = ?
            ORDER BY res.procedure_result_id
            SQL,
            'result',
            [$orderId]
        );
        $this->assertContainsOnlyString($results);
        return $results;
    }

    /**
     * @return list<string>
     */
    private function resultsForPatient(string $pubpid): array
    {
        $results = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT res.result FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            JOIN procedure_order AS po ON rep.procedure_order_id = po.procedure_order_id
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.pubpid = ?
            ORDER BY res.procedure_result_id
            SQL,
            'result',
            [$pubpid]
        );
        $this->assertContainsOnlyString($results);
        return $results;
    }
}
