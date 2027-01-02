<?php

/**
 * Integration tests for how the content of a received HL7 lab result is stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Josh Baiad <josh@joshbaiad.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Josh Baiad <josh@joshbaiad.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Covers what receive_hl7_results() writes to procedure_report and procedure_result.
 * ReceiveHl7ResultsOrderMatchTest covers which order a result is filed on.
 */
final class ReceiveHl7ResultsContentTest extends TestCase
{
    /** Marker on the procedure_providers row this test owns. */
    private const string LAB_MARKER = 'test-fixture-receive-hl7-content';

    /** Carried by every test patient, and by no other row, so tearDown can find them. */
    private const string LAST_NAME = 'Hlsevencontent';

    private const string PUBPID = 'hl7-content-patient';

    private const string COLLECTED = '20261201080000';

    private const string REPORTED = '20261201110000';

    private const string PDF = '%PDF-1.4 embedded lab report';

    private int $labId = 0;

    public static function setUpBeforeClass(): void
    {
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();
        require_once $projectDir . '/interface/orders/receive_hl7_results.inc.php';
    }

    protected function setUp(): void
    {
        $this->labId = QueryUtils::sqlInsert(
            'INSERT INTO procedure_providers SET name = ?, direction = ?',
            [self::LAB_MARKER, 'B']
        );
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
            [self::PUBPID, 'Existing', self::LAST_NAME, '1984-03-03', 'Male']
        );
    }

    protected function tearDown(): void
    {
        $this->removeDocuments();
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
        // A results-only message for an unknown patient also creates the rows below.
        $uuids = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT uuid FROM patient_data
            WHERE lname = ? AND uuid IS NOT NULL
            UNION
            SELECT ed.uuid FROM employer_data AS ed
            JOIN patient_data AS pd ON ed.pid = pd.pid
            WHERE pd.lname = ? AND ed.uuid IS NOT NULL
            UNION
            SELECT hd.uuid FROM history_data AS hd
            JOIN patient_data AS pd ON hd.pid = pd.pid
            WHERE pd.lname = ? AND hd.uuid IS NOT NULL
            SQL,
            'uuid',
            [self::LAST_NAME, self::LAST_NAME, self::LAST_NAME]
        );
        foreach ($uuids as $uuid) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE ur, um FROM uuid_registry AS ur
                JOIN uuid_mapping AS um ON ur.uuid = um.uuid
                WHERE um.target_uuid = ?
                SQL,
                [$uuid]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM uuid_registry WHERE uuid = ?', [$uuid]);
        }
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
        QueryUtils::sqlStatementThrowException(
            'DELETE ed FROM employer_data AS ed JOIN patient_data AS pd ON ed.pid = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE hd FROM history_data AS hd JOIN patient_data AS pd ON hd.pid = pd.pid WHERE pd.lname = ?',
            $byLastName
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE lname = ?', $byLastName);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_providers WHERE name = ?', [self::LAB_MARKER]);
    }

    #[Test]
    public function numericResultStoresEveryField(): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
        ]);

        $this->assertSame(['2026-12-01 08:00:00'], $this->reportColumn($orderId, 'date_collected'));
        $this->assertSame(['2026-12-01 11:00:00'], $this->reportColumn($orderId, 'date_report'));
        $this->assertSame(['WBC'], $this->resultColumn($orderId, 'result_code'));
        $this->assertSame(['White Blood Cell Count'], $this->resultColumn($orderId, 'result_text'));
        $this->assertSame(['N'], $this->resultColumn($orderId, 'result_data_type'));
        $this->assertSame(['7.5'], $this->resultColumn($orderId, 'result'));
        $this->assertSame(['K/uL'], $this->resultColumn($orderId, 'units'));
        $this->assertSame(['4.5-11.0'], $this->resultColumn($orderId, 'range'));
        $this->assertSame(['final'], $this->resultColumn($orderId, 'result_status'));
        $this->assertSame(['2026-12-01 11:00:00'], $this->resultColumn($orderId, 'date'));
    }

    #[Test]
    #[DataProvider('reportStatusProvider')]
    public function reportStatusIsTranslated(string $hl7Status, string $expected): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count', [25 => $hl7Status]),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
        ]);

        $this->assertSame([$expected], $this->reportColumn($orderId, 'report_status'));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reportStatusProvider(): array
    {
        return [
            'final' => ['F', 'final'],
            'preliminary' => ['P', 'prelim'],
            'corrected' => ['C', 'correct'],
            'canceled' => ['X', 'error'],
        ];
    }

    #[Test]
    #[DataProvider('abnormalFlagProvider')]
    public function abnormalFlagIsTranslated(string $hl7Flag, string $expected): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5', [8 => $hl7Flag]),
        ]);

        $this->assertSame([$expected], $this->resultColumn($orderId, 'abnormal'));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function abnormalFlagProvider(): array
    {
        return [
            'not sent' => ['', 'no'],
            'normal' => ['N', 'no'],
            'abnormal' => ['A', 'yes'],
            'high' => ['H', 'high'],
            'low' => ['L', 'low'],
            'critically high' => ['HH', 'vhigh'],
            'critically low' => ['LL', 'vlow'],
        ];
    }

    #[Test]
    #[DataProvider('structuredValueProvider')]
    public function structuredValueIsFlattened(
        string $dataType,
        string $value,
        string $expectedResult,
        string $expectedDataType,
    ): void {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx($dataType, 'WBC^White Blood Cell Count', $value),
        ]);

        $this->assertSame([$expectedResult], $this->resultColumn($orderId, 'result'));
        $this->assertSame([$expectedDataType], $this->resultColumn($orderId, 'result_data_type'));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function structuredValueProvider(): array
    {
        return [
            'coded with exceptions' => ['CWE', '12345^Coded Value^LN', '12345 (Coded Value)', 'C'],
            'structured numeric' => ['SN', '>^120', '> 120', 'S'],
        ];
    }

    #[Test]
    public function notesAreStoredWithTheSegmentTheyFollow(): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::segment('NTE', [1 => '1', 3 => 'Note about the report'], 3),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
            self::segment('NTE', [1 => '1', 3 => 'Note about the result'], 3),
        ]);

        $this->assertSame(['Note about the report'], array_map(trim(...), $this->reportColumn($orderId, 'report_notes')));
        $this->assertSame(['Note about the result'], array_map(trim(...), $this->resultColumn($orderId, 'comments')));
    }

    #[Test]
    public function repeatedTextResultsAreMergedInOrder(): void
    {
        $orderId = $this->insertOrder('NOTES');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'NOTES^Lab Notes'),
            self::obx('TX', 'NOTE^Lab Notes', 'Line one of text'),
            self::obx('TX', 'NOTE^Lab Notes', 'Line two of text'),
            self::obx('TX', 'NOTE^Lab Notes', 'Line three of text'),
        ]);

        $this->assertSame([''], $this->resultColumn($orderId, 'result'), 'The three segments should make one result');
        $this->assertSame(
            [implode("\n", ['Line one of text', 'Line two of text', 'Line three of text'])],
            array_map(trim(...), $this->resultColumn($orderId, 'comments'))
        );
    }

    #[Test]
    public function performingOrganizationIsStoredAsTheFacility(): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5', [
                23 => 'Test Lab',
                24 => '123 Main St^^Anytown^CA^90210^USA',
                25 => '12345^Example^Pat^Q^III^Dr.',
            ]),
        ]);

        $this->assertSame(
            [implode("\n", ['Test Lab', 'Dr. Pat Example Q III', '123 Main St', '', 'Anytown, CA 90210', 'USA'])],
            array_map(trim(...), $this->resultColumn($orderId, 'facility'))
        );
    }

    #[Test]
    public function zpsSegmentIsStoredAsTheFacility(): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
            self::zps(),
        ]);

        $this->assertSame(
            [implode("\n", ['Test Laboratory', '123 Lab St', 'Anytown CA 90210', '555-0100', 'Example Pat, MD'])],
            array_map(trim(...), $this->resultColumn($orderId, 'facility'))
        );
    }

    #[Test]
    #[DataProvider('embeddedDocumentProvider')]
    public function embeddedDocumentIsStoredWithItsResult(string $documentSegment): void
    {
        $orderId = $this->insertOrder('CBC');

        // Store the document as a file even on a site set to CouchDB, because tearDown() only removes files.
        $globals = OEGlobalsBag::getInstance();
        $storageMethod = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);
        try {
            $this->receiveForOrder($orderId, [
                self::obr($orderId, 'CBC^Complete Blood Count'),
                $documentSegment,
                self::zps(),
            ]);
        } finally {
            $globals->set('document_storage_method', $storageMethod);
        }

        $this->assertSame(['E'], $this->resultColumn($orderId, 'result_data_type'));
        $this->assertSame([''], $this->resultColumn($orderId, 'result'), 'The value is in the document');
        $this->assertStringStartsWith('Test Laboratory', implode('', $this->resultColumn($orderId, 'facility')));
        $hashes = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT d.hash
            FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            JOIN documents AS d ON res.document_id = d.id
            WHERE rep.procedure_order_id = ? AND d.mimetype = ?
            SQL,
            'hash',
            [$orderId, 'application/pdf']
        );
        $this->assertSame([hash('sha3-512', self::PDF)], $hashes, 'The result should link to the PDF that was sent');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function embeddedDocumentProvider(): array
    {
        $encoded = base64_encode(self::PDF);
        return [
            'OBX of type ED' => [self::obx('ED', 'PDF^Report', '^^PDF^Base64^' . $encoded)],
            'ZEF segment' => [self::segment('ZEF', [1 => '1', 2 => $encoded], 2)],
        ];
    }

    #[Test]
    public function spmSegmentIsStoredAsTheSpecimen(): void
    {
        $orderId = $this->insertOrder('CBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'CBC^Complete Blood Count'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
            self::segment('SPM', [1 => '1', 4 => '119297000^BLD^SCT^BldSpc^Blood^99USA^^^Blood Specimen'], 24),
        ]);

        $this->assertSame(['Blood Specimen'], $this->reportColumn($orderId, 'specimen_num'));
        $this->assertSame(
            ['Specimen type: Blood Specimen'],
            array_map(trim(...), $this->reportColumn($orderId, 'report_notes'))
        );
    }

    #[Test]
    public function eachObrGetsItsOwnReportAndResult(): void
    {
        $orderId = $this->insertOrder('WBC', 'RBC');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'WBC^White Blood Cell'),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
            self::obr($orderId, 'RBC^Red Blood Cell'),
            self::obx('NM', 'RBC^Red Blood Cell Count', '4.8'),
        ]);

        $this->assertCount(2, $this->reportColumn($orderId, 'report_status'));
        $this->assertSame(['WBC', 'RBC'], $this->resultColumn($orderId, 'ordered_code'));
        $this->assertSame(['7.5', '4.8'], $this->resultColumn($orderId, 'result'));
    }

    #[Test]
    public function childReportNamesItsParentResult(): void
    {
        $orderId = $this->insertOrder('PANEL', 'CHILD');

        $this->receiveForOrder($orderId, [
            self::obr($orderId, 'PANEL^Panel Test', [3 => 'FILL001']),
            self::obx('NM', 'WBC^White Blood Cell', '7.5'),
            // OBR-26 names the parent result and OBR-29 the parent's filler number.
            self::obr($orderId, 'CHILD^Child Test', [3 => 'FILL002', 26 => 'WBC&White Blood Cell^', 29 => '^FILL001']),
            self::obx('NM', 'CHILDRES^Child Result', '99.0'),
        ]);

        $this->assertSame(
            ['', 'This is a child of result WBC with value "7.5".'],
            array_map(trim(...), $this->reportColumn($orderId, 'report_notes'))
        );
        $this->assertSame(['PANEL', 'CHILD'], $this->resultColumn($orderId, 'ordered_code'));
        $this->assertSame(['7.5', '99.0'], $this->resultColumn($orderId, 'result'));
    }

    #[Test]
    public function resultsOnlyMessageForAnUnknownPatientCreatesThePatient(): void
    {
        $this->receive([
            self::pid('Newcomer', '19991231', 'F'),
            self::segment('OBR', [1 => '1', 2 => 'NEW-0001', 3 => 'FILL-NEW-0001', 4 => 'CBC^Complete Blood Count', 7 => self::COLLECTED, 22 => self::REPORTED, 25 => 'F'], 30),
            self::obx('NM', 'WBC^White Blood Cell Count', '7.5'),
        ], 'R');

        $patients = QueryUtils::fetchRecords(
            'SELECT DOB, sex FROM patient_data WHERE lname = ? AND fname = ?',
            [self::LAST_NAME, 'Newcomer']
        );
        $this->assertSame([['DOB' => '1999-12-31', 'sex' => 'Female']], $patients);
        $results = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT res.result FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            JOIN procedure_order AS po ON rep.procedure_order_id = po.procedure_order_id
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.lname = ? AND pd.fname = ?
            SQL,
            'result',
            [self::LAST_NAME, 'Newcomer']
        );
        $this->assertSame(['7.5'], $results, 'The result should be filed for the new patient');
    }

    /**
     * @param list<string> $segments the OBR segments and what follows them
     */
    private function receiveForOrder(int $orderId, array $segments): void
    {
        $this->receive([
            self::pid('Existing', '19840303', 'M'),
            self::segment('ORC', [1 => 'RE', 2 => (string) $orderId], 2),
            ...$segments,
        ], 'B');
    }

    /**
     * @param list<string> $segments every segment after MSH
     */
    private function receive(array $segments, string $direction): void
    {
        $header = self::segment('MSH', [1 => '^~\\&', 2 => 'LAB', 3 => 'LABFAC', 4 => 'EMR', 5 => 'CLINIC', 6 => '20261201120000', 8 => 'ORU^R01', 9 => 'MSG0001', 10 => 'P', 11 => '2.3'], 11);
        $hl7 = implode(chr(13), [$header, ...$segments]) . chr(13);
        $matchRequests = [];
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING);
        try {
            $response = receive_hl7_results($hl7, $matchRequests, $this->labId, $direction);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings, 'Receiving the message should not raise PHP warnings');
        $this->assertArrayNotHasKey('fatal', $response, 'Receiving the message should not fail: ' . json_encode($response));
    }

    private static function pid(string $firstName, string $dob, string $sex): string
    {
        return self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^' . $firstName, 7 => $dob, 8 => $sex], 20);
    }

    /**
     * @param array<int, string> $fields fields to add or replace
     */
    private static function obr(int $orderId, string $procedure, array $fields = []): string
    {
        return self::segment('OBR', $fields + [1 => '1', 2 => (string) $orderId, 4 => $procedure, 7 => self::COLLECTED, 22 => self::REPORTED, 25 => 'F'], 30);
    }

    /**
     * @param array<int, string> $fields fields to add or replace
     */
    private static function obx(string $dataType, string $observation, string $value, array $fields = []): string
    {
        return self::segment('OBX', $fields + [1 => '1', 2 => $dataType, 3 => $observation, 5 => $value, 6 => 'K/uL', 7 => '4.5-11.0', 8 => 'N', 11 => 'F', 14 => self::REPORTED], 25);
    }

    private static function zps(): string
    {
        return self::segment('ZPS', [
            1 => '1',
            2 => 'LABX001',
            3 => 'Test Laboratory',
            4 => '123 Lab St^^Anytown^CA^90210',
            5 => '555-0100',
            7 => 'Example^Pat^MD',
            9 => 'CLIA123',
        ], 9);
    }

    /**
     * Remove the documents filed for the test patients, with their files and registered UUIDs.
     */
    private function removeDocuments(): void
    {
        $filesystem = new Filesystem();
        $documents = QueryUtils::fetchRecords(
            'SELECT d.id, d.uuid, d.drive_uuid, d.url FROM documents AS d JOIN patient_data AS pd ON d.foreign_id = pd.pid WHERE pd.lname = ?',
            [self::LAST_NAME]
        );
        foreach ($documents as $document) {
            $this->assertIsString($document['url']);
            $file = substr($document['url'], strlen('file://'));
            $filesystem->remove($file);
            // Storing the document made a directory for the test patient.
            if (!(new \FilesystemIterator(dirname($file)))->valid()) {
                $filesystem->remove(dirname($file));
            }
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM uuid_registry WHERE uuid IN (?, ?)',
                [$document['uuid'], $document['drive_uuid']]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$document['id']]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$document['id']]);
        }
    }

    /**
     * Send every field up to $lastField, so the receiver never reads past the end.
     * MSH counts its field separator as field 1, so its encoding characters sit at index 1.
     *
     * @param array<int, string> $fields
     */
    private static function segment(string $id, array $fields, int $lastField): string
    {
        return implode('|', [$id, ...array_values(array_replace(array_fill(1, $lastField, ''), $fields))]);
    }

    private function insertOrder(string ...$procedureCodes): int
    {
        $orderId = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO procedure_order (patient_id, lab_id, date_ordered)
            SELECT
                pid,
                ?,
                ?
            FROM patient_data
            WHERE pubpid = ?
            SQL,
            [$this->labId, '2026-11-01 09:00:00', self::PUBPID]
        );
        foreach (array_values($procedureCodes) as $index => $code) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO procedure_order_code SET procedure_order_id = ?, procedure_order_seq = ?, procedure_code = ?',
                [$orderId, $index + 1, $code]
            );
        }
        return $orderId;
    }

    /**
     * @return list<string> the column from each report on the order, in the order they were ordered
     */
    private function reportColumn(int $orderId, string $column): array
    {
        $values = QueryUtils::fetchTableColumn(
            'SELECT * FROM procedure_report WHERE procedure_order_id = ? ORDER BY procedure_order_seq',
            $column,
            [$orderId]
        );
        $this->assertContainsOnlyString($values);
        return $values;
    }

    /**
     * @return list<string> the column from each result on the order; ordered_code is the code of its procedure
     */
    private function resultColumn(int $orderId, string $column): array
    {
        $values = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT
                res.*,
                pc.procedure_code AS ordered_code
            FROM procedure_result AS res
            JOIN
                procedure_report AS rep
                ON res.procedure_report_id = rep.procedure_report_id
            JOIN
                procedure_order_code AS pc
                ON
                    rep.procedure_order_id = pc.procedure_order_id
                    AND rep.procedure_order_seq = pc.procedure_order_seq
            WHERE rep.procedure_order_id = ?
            ORDER BY rep.procedure_order_seq, res.procedure_result_id
            SQL,
            $column,
            [$orderId]
        );
        $this->assertContainsOnlyString($values);
        return $values;
    }
}
