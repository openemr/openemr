<?php

/**
 * Integration tests for how a results-only lab file finds the order it belongs to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Claudio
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
final class ReceiveHl7ResultsOrderMatchTest extends TestCase
{
    /** Marker on the procedure_providers row this test owns. */
    private const string LAB_MARKER = 'test-fixture-receive-hl7-order-match';

    /** A numeric placer order number (OBR-2), which every release has keyed orders on. */
    private const string ACCESSION = '4410023';

    /** The filler ID (OBR-3) sent with the first report on an order. */
    private const string FIRST_FILLER = 'FILL-0001';

    /** A placer number that earlier releases ignored because it does not cast to an integer. */
    private const string ALPHANUMERIC_PLACER = 'ACC123';

    /** A PID-18 patient account number. */
    private const string PATIENT_ACCOUNT = 'ACCT-2026-0001';

    /** A PV1-19 visit number sent instead of PID-18. */
    private const string VISIT_NUMBER = 'VISIT-2026-0001';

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

    #[Test]
    public function fullLengthFillerIdIsStoredInFull(): void
    {
        $longFiller = str_repeat('FILL-0001-', 7) . 'ABCDE'; // 75 characters

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '0', $longFiller));

        $orderId = $this->orderIdForFiller(self::FIRST_PUBPID, $longFiller);
        $row = $this->orderRow($orderId);
        $this->assertSame($longFiller, $row['filler_order_number']);
        $this->assertSame(substr($longFiller, 0, 20), $row['external_id'], 'The legacy column still holds its 20 characters');
        $this->assertSame(['110'], $this->resultsOnOrder($orderId));
    }

    #[Test]
    public function fillerIdsSharingTheirFirstTwentyCharactersResolveSeparately(): void
    {
        $fillerA = 'FILL-0001-2026-12-01-A';
        $fillerB = 'FILL-0001-2026-12-01-B';
        $sharedPrefix = substr($fillerB, 0, 20);
        // B is older, so the legacy newest-row fallback would pick A.
        $orderB = $this->insertOrder(self::FIRST_PUBPID, 'LEGACY-B', $sharedPrefix, null, $fillerB);
        $orderA = $this->insertOrder(self::FIRST_PUBPID, 'LEGACY-A', $sharedPrefix, null, $fillerA);

        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '0', $fillerB));

        $this->assertSame(['110'], $this->resultsOnOrder($orderB));
        $this->assertSame([], $this->resultsOnOrder($orderA));
        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
    }

    #[Test]
    public function changedPlacerStillFindsTheOrderByItsFullFiller(): void
    {
        $filler = 'FILL-0001-2026-12-01-C';
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', 'PLACER-ONE', $filler));
        $this->receive($this->message('Firstaccession', '19700101', 'M', '111', 'PLACER-TWO', $filler));

        $orderId = $this->orderIdForFiller(self::FIRST_PUBPID, $filler);
        $this->assertSame(['110', '111'], $this->resultsOnOrder($orderId));
        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'No new order should be created');
    }

    #[Test]
    public function patientAccountNumberComesFromPid18(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '0', 'FILL-ACCOUNT-1', self::PATIENT_ACCOUNT));

        $row = $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-ACCOUNT-1'));
        $this->assertSame(self::PATIENT_ACCOUNT, $row['patient_account_number']);
        $this->assertNull($row['account'], 'The LabCorp facility account must not be reused for PID-18');
    }

    #[Test]
    public function patientAccountNumberFallsBackToPv119(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '0', 'FILL-ACCOUNT-2', null, self::VISIT_NUMBER));

        $row = $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-ACCOUNT-2'));
        $this->assertSame(self::VISIT_NUMBER, $row['patient_account_number']);
    }

    #[Test]
    public function explicitNullOrderNumbersDoNotKeyOrdersOnLiteralNull(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '""', '""'));
        $this->receive($this->message('Firstaccession', '19700101', 'M', '111', '""', '""'));

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'Each report with explicit null order numbers gets its own order');
        $this->assertSame(0, $this->orderCountKeyedOn(self::FIRST_PUBPID, '""'), 'An explicit null OBR-3 must not become a control ID');
        $this->assertSame(['110', '111'], $this->resultsForPatient(self::FIRST_PUBPID));
    }

    #[Test]
    public function explicitNullPv119IsNotStoredAsPatientAccount(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110', '0', 'FILL-ACCOUNT-NULL-VISIT', null, '""'));

        $row = $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-ACCOUNT-NULL-VISIT'));
        $this->assertNull($row['patient_account_number'], 'An explicit null PV1-19 is not an account number');
    }

    #[Test]
    public function patientAccountFromPid18WinsWhenPv119ArrivesFirst(): void
    {
        $this->receive($this->message(
            'Firstaccession',
            '19700101',
            'M',
            '110',
            '0',
            'FILL-ACCOUNT-3',
            self::PATIENT_ACCOUNT,
            self::VISIT_NUMBER,
            null,
            true
        ));

        $row = $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-ACCOUNT-3'));
        $this->assertSame(
            self::PATIENT_ACCOUNT,
            $row['patient_account_number'],
            'PID-18 is the account even when PV1-19 arrived before it'
        );
    }

    #[Test]
    public function bidirectionalMessageStoresTheIdentifiersTheLabSent(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $this->receive(
            $this->message('Firstaccession', '19700101', 'M', '110', (string) $orderId, 'FILL-B-0001', self::PATIENT_ACCOUNT),
            false,
            'B'
        );

        $row = $this->orderRow($orderId);
        $this->assertSame((string) $orderId, $row['placer_order_number']);
        $this->assertSame('FILL-B-0001', $row['filler_order_number']);
        $this->assertSame(self::PATIENT_ACCOUNT, $row['patient_account_number']);
        $this->assertSame('FILL-B-0001', $row['control_id']);

        // A later report must not replace what the first one sent.
        $this->receive(
            $this->message('Firstaccession', '19700101', 'M', '111', (string) $orderId, 'FILL-B-0002', 'ACCT-LATER'),
            false,
            'B'
        );

        $row = $this->orderRow($orderId);
        $this->assertSame((string) $orderId, $row['placer_order_number']);
        $this->assertSame('FILL-B-0001', $row['filler_order_number']);
        $this->assertSame(self::PATIENT_ACCOUNT, $row['patient_account_number']);
    }

    #[Test]
    public function bidirectionalPlaceholderPlacerDoesNotBlockTheRealPlacer(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $this->receive(
            $this->message('Firstaccession', '19700101', 'M', '110', '0', 'FILL-B-0001', null, null, $orderId),
            false,
            'B'
        );

        $row = $this->orderRow($orderId);
        $this->assertNull($row['placer_order_number'], 'An all-zero OBR-2 is a placeholder, not a placer number');
        $this->assertSame('FILL-B-0001', $row['filler_order_number']);

        $this->receive(
            $this->message('Firstaccession', '19700101', 'M', '111', (string) $orderId, 'FILL-B-0002', null, null, $orderId),
            false,
            'B'
        );

        $row = $this->orderRow($orderId);
        $this->assertSame((string) $orderId, $row['placer_order_number'], 'A later report may still record the real placer number');
    }

    #[Test]
    public function bidirectionalMessageWithoutPid18KeepsVisitNumberOutOfTheAccount(): void
    {
        $encounterId = 123456;
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $encounterId);

        $this->receive(
            $this->message(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                (string) $orderId,
                'FILL-B-0003',
                null,
                (string) $encounterId
            ),
            false,
            'B'
        );

        $row = $this->orderRow($orderId);
        $this->assertNull(
            $row['patient_account_number'],
            'PV1-19 is our encounter number on a bidirectional feed, not an account'
        );
        $this->assertSame('FILL-B-0003', $row['filler_order_number']);
    }

    #[Test]
    public function repeatedPatientGroupsUseTheirOwnVisitNumber(): void
    {
        $firstEncounter = 234567;
        $secondEncounter = 234568;
        $firstOrderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $firstEncounter);
        $secondOrderId = $this->insertOrder(self::SECOND_PUBPID, '', encounterId: $secondEncounter);

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                visitNumber: (string) $firstEncounter,
                placer: (string) $firstOrderId,
                filler: 'FILL-GROUP-1',
                orderId: $firstOrderId,
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '120',
                visitNumber: (string) $secondEncounter,
                placer: (string) $secondOrderId,
                filler: 'FILL-GROUP-2',
                orderId: $secondOrderId,
            );

        $this->receive($hl7, false, 'B');

        $this->assertSame(
            'FILL-GROUP-1',
            $this->orderRow($firstOrderId)['filler_order_number'],
            'The first group keeps its own encounter'
        );
        $this->assertSame(
            'FILL-GROUP-2',
            $this->orderRow($secondOrderId)['filler_order_number'],
            'The second group must not be checked against the first group visit number'
        );
    }

    #[Test]
    public function repeatedPatientGroupsDoNotShareAPid18Account(): void
    {
        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                placer: '0',
                filler: 'FILL-SHARE-1',
                patientAccount: 'ACCOUNT-A',
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '120',
                placer: '0',
                filler: 'FILL-SHARE-2',
                visitNumber: 'VISIT-B',
            );

        $this->receive($hl7);

        $this->assertSame(
            'ACCOUNT-A',
            $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-SHARE-1'))['patient_account_number']
        );
        $this->assertSame(
            'VISIT-B',
            $this->orderRow($this->orderIdForFiller(self::SECOND_PUBPID, 'FILL-SHARE-2'))['patient_account_number'],
            'An empty PID-18 must not leave the first patient account on the second order'
        );
    }

    #[Test]
    public function repeatedPatientGroupsDoNotShareAVisitNumber(): void
    {
        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                placer: '0',
                filler: 'FILL-SHARE-3',
                visitNumber: 'VISIT-A',
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '120',
                placer: '0',
                filler: 'FILL-SHARE-4',
                visitNumber: '',
            );

        $this->receive($hl7);

        $this->assertSame(
            'VISIT-A',
            $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-SHARE-3'))['patient_account_number']
        );
        $this->assertNull(
            $this->orderRow($this->orderIdForFiller(self::SECOND_PUBPID, 'FILL-SHARE-4'))['patient_account_number'],
            'An empty PV1-19 must clear the first group visit number'
        );
    }

    #[Test]
    public function repeatedPatientGroupWithNoPv1DoesNotShareThePreviousVisit(): void
    {
        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                placer: '0',
                filler: 'FILL-NOVISIT-1',
                visitNumber: 'VISIT-A',
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '120',
                placer: '0',
                filler: 'FILL-NOVISIT-2',
                visitNumber: null,
            );

        $this->receive($hl7);

        $this->assertSame(
            'VISIT-A',
            $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-NOVISIT-1'))['patient_account_number']
        );
        $this->assertNull(
            $this->orderRow($this->orderIdForFiller(self::SECOND_PUBPID, 'FILL-NOVISIT-2'))['patient_account_number'],
            'A group that omits PV1 must not inherit the previous group visit'
        );
    }

    #[Test]
    public function bidirectionalRepeatedPatientGroupWithNoPv1DoesNotReuseThePreviousEncounter(): void
    {
        $firstEncounter = 345678;
        $secondEncounter = 345679;
        $firstOrderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $firstEncounter);
        $secondOrderId = $this->insertOrder(self::SECOND_PUBPID, '', encounterId: $secondEncounter);

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                placer: (string) $firstOrderId,
                filler: 'FILL-NOVISIT-B1',
                visitNumber: (string) $firstEncounter,
                orderId: $firstOrderId,
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '120',
                placer: (string) $secondOrderId,
                filler: 'FILL-NOVISIT-B2',
                visitNumber: null,
                orderId: $secondOrderId,
            );

        $this->receive($hl7, false, 'B');

        $this->assertSame('FILL-NOVISIT-B1', $this->orderRow($firstOrderId)['filler_order_number']);
        $this->assertSame(
            'FILL-NOVISIT-B2',
            $this->orderRow($secondOrderId)['filler_order_number'],
            'The second group must not be checked against the first group encounter'
        );
    }

    #[Test]
    public function patientAccountDoesNotCarryToTheNextMessageInABatch(): void
    {
        $firstMessage = $this->message('Firstaccession', '19700101', 'M', '110', '0', 'FILL-BATCH-1', 'ACCOUNT-A');
        $secondMessage = $this->message('Secondaccession', '19800202', 'F', '120', '0', 'FILL-BATCH-2');

        $this->receive($firstMessage . $secondMessage);

        $first = $this->orderRow($this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-BATCH-1'));
        $second = $this->orderRow($this->orderIdForFiller(self::SECOND_PUBPID, 'FILL-BATCH-2'));

        $this->assertSame('ACCOUNT-A', $first['patient_account_number']);
        $this->assertNull($second['patient_account_number'], 'The first patient account must not reach the second');
    }

    #[Test]
    public function messageWithoutSeparatorsIsRejected(): void
    {
        $matchRequests = [];

        $hl7 = 'MSH';
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'R');
        $this->assertTrue($response['fatal']);
        $this->assertStringContainsString(
            'missing a field or component separator',
            $this->messageText($response)
        );

        $hl7 = 'MSH|';
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'R');
        $this->assertTrue($response['fatal']);
        $this->assertStringContainsString(
            'missing a field or component separator',
            $this->messageText($response)
        );

        $hl7 = 'MSH';
        $this->assertFalse(match_lab($hl7, ''), 'A lab file without a field separator matches no lab');
    }

    #[Test]
    public function bidirectionalObrWithoutPlacerRecordsItsFiller(): void
    {
        $encounterId = 234567;
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $encounterId);

        // The first OBR names the order but has no filler. The second leaves
        // OBR-2 empty, so it reuses the first OBR's order, and sends the filler.
        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                (string) $orderId,
                '',
                visitNumber: (string) $encounterId,
                orderId: $orderId
            )
            . self::segment('OBR', [1 => '2', 3 => 'FILL-SECOND-OBR', 4 => '2345-7^Glucose', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '111', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13);

        $this->receive($hl7, false, 'B');

        $this->assertSame('FILL-SECOND-OBR', $this->orderRow($orderId)['filler_order_number']);
        $this->assertSame(['110', '111'], $this->resultsOnOrder($orderId));
    }

    #[Test]
    public function bidirectionalExplicitNullPv119IsNotAnInvalidEncounter(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: 345678);

        $this->receive(
            $this->message(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                (string) $orderId,
                'FILL-NULL-VISIT-B',
                null,
                '""',
                $orderId
            ),
            false,
            'B'
        );

        $this->assertSame('FILL-NULL-VISIT-B', $this->orderRow($orderId)['filler_order_number']);
        $this->assertSame(['110'], $this->resultsOnOrder($orderId));
    }

    #[Test]
    #[DataProvider('dryRunProvider')]
    public function bidirectionalCachedObrRejectsEncounterMismatch(bool $dryRun): void
    {
        $firstEncounter = 345678;
        $secondEncounter = 345679;
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $firstEncounter);

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '110',
                placer: (string) $orderId,
                filler: '',
                visitNumber: (string) $firstEncounter,
                orderId: $orderId
            )
            . self::segment('PV1', [1 => '1', 19 => (string) $secondEncounter], 19) . chr(13)
            . self::segment('OBR', [1 => '2', 3 => 'FILL-WRONG-ENCOUNTER', 4 => '2345-7^Glucose', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '111', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13);

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B', $dryRun);

        $this->assertTrue($response['fatal']);
        $this->assertStringContainsString(
            "Encounter ID '$firstEncounter' for OBR placer order number '$orderId' does not match the PV1 encounter number '$secondEncounter'",
            $this->messageText($response)
        );
        $this->assertNull(
            $this->orderRow($orderId)['filler_order_number'],
            'An OBR for another encounter must not record its filler on the cached order'
        );
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dryRunProvider(): array
    {
        return [
            'live' => [false],
            'dry run' => [true],
        ];
    }

    #[Test]
    #[DataProvider('childObrEncounterProvider')]
    public function childObrValidatesTheParentOrderEncounter(bool $pv119MatchesParent): void
    {
        $parentEncounter = 456701;
        $otherEncounter = 456702;
        $parentOrderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $parentEncounter);
        $otherOrderId = $this->insertOrder(self::FIRST_PUBPID, '', encounterId: $otherEncounter);

        // Another OBR caches its order after the parent report is buffered.
        // The child leaves OBR-2 empty and names the first report in OBR-29.
        $hl7 = self::messageHeader()
            . self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^Firstaccession', 7 => '19700101', 8 => 'M', 18 => ''], 20) . chr(13)
            . self::segment('PV1', [1 => '1', 19 => (string) $parentEncounter], 19) . chr(13)
            . self::segment('OBR', [1 => '1', 2 => (string) $parentOrderId, 3 => 'FILL-PARENT', 4 => '80053^Comprehensive Metabolic Panel', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '100', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13)
            . self::segment('PV1', [1 => '1', 19 => (string) $otherEncounter], 19) . chr(13)
            . self::segment('OBR', [1 => '2', 2 => (string) $otherOrderId, 3 => 'FILL-OTHER', 4 => '80053^Comprehensive Metabolic Panel', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '200', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13);

        if ($pv119MatchesParent) {
            $hl7 .= self::segment('PV1', [1 => '1', 19 => (string) $parentEncounter], 19) . chr(13);
        }

        $hl7 .= self::segment('OBR', [1 => '3', 3 => 'FILL-CHILD', 4 => '2345-7^Glucose', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F', 26 => '1^1', 29 => '1^FILL-PARENT'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '300', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13);

        if ($pv119MatchesParent) {
            $this->receive($hl7, false, 'B');

            $this->assertSame(['100', '300'], $this->resultsOnOrder($parentOrderId));
            $this->assertSame(['200'], $this->resultsOnOrder($otherOrderId));
            return;
        }

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B');

        $this->assertTrue($response['fatal'] ?? false, 'A child for another encounter must be rejected');
        $this->assertStringContainsString(
            "Encounter ID '$parentEncounter' for OBR placer order number '$parentOrderId' does not match the PV1 encounter number '$otherEncounter'",
            $this->messageText($response)
        );
        $this->assertSame([], $this->resultsOnOrder($parentOrderId), 'A child for another encounter must not be filed on the parent order');
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function childObrEncounterProvider(): array
    {
        return [
            'PV1 matches the parent order' => [true],
            'PV1 matches the cached other order' => [false],
        ];
    }

    #[Test]
    public function childObrCannotUseParentReportFromEarlierPatientGroup(): void
    {
        $parentOrderId = $this->insertOrder(self::FIRST_PUBPID, '');
        $secondOrderId = $this->insertOrder(self::SECOND_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $parentOrderId,
                filler: 'FILL-PARENT-GROUP'
            )
            . $this->patientGroup(
                'Secondaccession',
                '19800202',
                'F',
                '200',
                placer: (string) $secondOrderId,
                filler: 'FILL-VALID-SECOND-GROUP'
            )
            . self::segment('OBR', [1 => '3', 2 => '', 3 => 'FILL-CHILD-GROUP', 4 => '2345-7^Glucose', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F', 26 => '1^1', 29 => '1^FILL-PARENT-GROUP'], 30) . chr(13)
            . self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => '300', 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25) . chr(13);

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B');

        $this->assertTrue($response['fatal'] ?? false, 'A child naming a parent report from another patient group must be rejected');
        $this->assertStringContainsString(
            'Parent report not found in this patient group: FILL-PARENT-GROUP',
            $this->messageText($response)
        );
        $this->assertSame([], $this->resultsOnOrder($parentOrderId), 'The child must not file results on the first patient order');
        $this->assertSame(
            [],
            $this->resultsOnOrder($secondOrderId),
            'The child must not file results on the preceding order in the second patient group'
        );
        $this->assertSame(1, $this->orderCount(self::SECOND_PUBPID), 'The rejected child must not create an order for the second patient');
    }

    #[Test]
    public function childObrWithOwnPlacerOrderAndMissingParentFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $precedingOrderId,
                filler: 'FILL-PRECEDING-PARENT'
            )
            . self::childObrSegment(2, (string) $childOrderId, 'FILL-CHILD-PLACER', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'B');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The child must not file on the preceding order');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId), 'The child must file on its OBR-2 order');
        $this->assertSame('FILL-PRECEDING-PARENT', $this->orderRow($precedingOrderId)['filler_order_number']);
        $this->assertSame('FILL-CHILD-PLACER', $this->orderRow($childOrderId)['filler_order_number']);
    }

    #[Test]
    public function childObrWithOwnOrcOrderAndMissingParentFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $precedingOrderId,
                filler: 'FILL-PRECEDING-ORC'
            )
            . self::segment('ORC', [1 => 'RE', 2 => (string) $childOrderId], 2) . chr(13)
            . self::childObrSegment(2, '', 'FILL-CHILD-ORC', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'B');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The child must not file on the preceding order');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId), 'The child must file on its ORC-2 order');
        $this->assertSame('FILL-CHILD-ORC', $this->orderRow($childOrderId)['filler_order_number']);
    }

    #[Test]
    public function childObrWithoutOwnOrderDoesNotReusePrecedingOrcOrder(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $orderId,
                filler: 'FILL-PRECEDING-ORC',
                orderId: $orderId
            )
            . self::childObrSegment(2, '', 'FILL-CHILD-NO-ORDER', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B');

        $this->assertTrue(
            $response['fatal'] ?? false,
            'A child without its own order number must not reuse the preceding ORC order'
        );
        $this->assertStringContainsString(
            'Parent report not found in this patient group: FILL-PARENT-NOT-SENT',
            $this->messageText($response)
        );
        $this->assertSame([], $this->resultsOnOrder($orderId), 'The rejected child must not file results on the preceding order');
        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'The rejected child must not create an order');
    }

    #[Test]
    public function childObrWithOwnOrcOrderAndPlaceholderObrPlacerFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $precedingOrderId,
                filler: 'FILL-PRECEDING-PLACEHOLDER'
            )
            . self::segment('ORC', [1 => 'RE', 2 => (string) $childOrderId], 2) . chr(13)
            . self::childObrSegment(2, '0000', 'FILL-CHILD-PLACEHOLDER', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'B');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The child must not file on the preceding order');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId), 'A placeholder OBR-2 must not clear the ORC order');
        $this->assertSame('FILL-CHILD-PLACEHOLDER', $this->orderRow($childOrderId)['filler_order_number']);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function placeholderOrcPlacerProvider(): array
    {
        return [
            'empty' => [''],
            'all zeros' => ['0000'],
        ];
    }

    #[Test]
    #[DataProvider('placeholderOrcPlacerProvider')]
    public function childObrAfterPlaceholderOrcDoesNotReusePrecedingOrder(string $orcPlacer): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $orderId,
                filler: 'FILL-PRECEDING-ORC',
                orderId: $orderId
            )
            . self::segment('ORC', [1 => 'RE', 2 => $orcPlacer], 2) . chr(13)
            . self::childObrSegment(2, '', 'FILL-CHILD-AFTER-ORC', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B');

        $this->assertTrue(
            $response['fatal'] ?? false,
            'A placeholder ORC-2 is not an order number of the child'
        );
        $this->assertStringContainsString(
            'Parent report not found in this patient group: FILL-PARENT-NOT-SENT',
            $this->messageText($response)
        );
        $this->assertSame([], $this->resultsOnOrder($orderId), 'The rejected child must not file on the preceding order');
        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'The rejected child must not create an order');
    }

    #[Test]
    public function nonNumericOrcPlacerDoesNotCountAsOwnOrderForChild(): void
    {
        $orderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $orderId,
                filler: 'FILL-PRECEDING-ORC',
                orderId: $orderId
            )
            . self::segment('ORC', [1 => 'RE', 2 => self::ALPHANUMERIC_PLACER], 2) . chr(13)
            . self::childObrSegment(2, '', 'FILL-CHILD-NONNUMERIC-ORC', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, 'B');

        $this->assertTrue(
            $response['fatal'] ?? false,
            'A non-numeric ORC-2 cannot select an order of its own'
        );
        $this->assertStringContainsString(
            'Parent report not found in this patient group: FILL-PARENT-NOT-SENT',
            $this->messageText($response)
        );
        $this->assertSame([], $this->resultsOnOrder($orderId), 'The rejected child must not file on the preceding order');
        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'The rejected child must not create an order');
    }

    #[Test]
    public function resultsOnlyChildWithOwnPlacerAndMissingParentFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '111', null, '111');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '222', null, '222');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: '111',
                filler: 'FILL-PRECEDING-R'
            )
            . self::childObrSegment(2, '222', 'FILL-CHILD-R', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'R');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The child must not file on the preceding order');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId), 'The child must file on its own OBR-2 order');
    }

    #[Test]
    public function resultsOnlySecondObrWithOwnPlacerFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '111', null, '111');
        $secondOrderId = $this->insertOrder(self::FIRST_PUBPID, '222', null, '222');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: '111',
                filler: 'FILL-FIRST-R'
            )
            . self::segment('OBR', [1 => '2', 2 => '222', 3 => 'FILL-SECOND-R', 4 => '2345-7^Glucose', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30) . chr(13)
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'R');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The second OBR must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The second OBR must not file on the first OBR order');
        $this->assertSame(['300'], $this->resultsOnOrder($secondOrderId), 'The second OBR must file on its own OBR-2 order');
    }

    #[Test]
    public function resultsOnlySoleChildObrWithMissingParentCreatesItsOwnOrder(): void
    {
        $hl7 = self::messageHeader()
            . self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^Firstaccession', 7 => '19700101', 8 => 'M', 18 => ''], 20) . chr(13)
            . self::childObrSegment(1, '', 'FILL-CHILD-ONLY-R', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'R');

        $this->assertSame(2, $this->orderCount(self::FIRST_PUBPID), 'The sole child OBR must create its own order');
        $childOrderId = $this->orderIdForFiller(self::FIRST_PUBPID, 'FILL-CHILD-ONLY-R');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId));
        $this->assertSame([], $this->resultsOnOrder($this->existingOrderId));
    }

    #[Test]
    public function resultsOnlyChildObrAfterAnotherObrWithMissingParentFilesItsOwnOrder(): void
    {
        $precedingOrderId = $this->insertOrder(self::FIRST_PUBPID, '111', null, '111');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '', null, null, 'FILL-CHILD-AFTER-R');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: '111',
                filler: 'FILL-PRECEDING-R'
            )
            . self::childObrSegment(2, '', 'FILL-CHILD-AFTER-R', 'FILL-PARENT-NOT-SENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'R');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100'], $this->resultsOnOrder($precedingOrderId), 'The child must not file on the preceding order');
        $this->assertSame(['300'], $this->resultsOnOrder($childOrderId), 'The child must file on its OBR-3 order');
    }

    #[Test]
    public function childObrWithOwnPlacerAndPresentParentFilesOnParentOrder(): void
    {
        $parentOrderId = $this->insertOrder(self::FIRST_PUBPID, '');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: (string) $parentOrderId,
                filler: 'FILL-PRESENT-PARENT'
            )
            . self::childObrSegment(2, (string) $childOrderId, 'FILL-CHILD-PARENT-FOUND', 'FILL-PRESENT-PARENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'B');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100', '300'], $this->resultsOnOrder($parentOrderId), 'The present parent overrides the child OBR-2');
        $this->assertSame([], $this->resultsOnOrder($childOrderId), 'The child must not file on its OBR-2 when the parent is present');
    }

    #[Test]
    public function resultsOnlyChildObrWithOwnPlacerAndPresentParentFilesOnParentOrder(): void
    {
        $parentOrderId = $this->insertOrder(self::FIRST_PUBPID, '111', null, '111', 'FILL-PRESENT-PARENT');
        $childOrderId = $this->insertOrder(self::FIRST_PUBPID, '222', null, '222', 'FILL-CHILD-PARENT-FOUND');

        $hl7 = self::messageHeader()
            . $this->patientGroup(
                'Firstaccession',
                '19700101',
                'M',
                '100',
                placer: '111',
                filler: 'FILL-PRESENT-PARENT'
            )
            . self::childObrSegment(2, '222', 'FILL-CHILD-PARENT-FOUND', 'FILL-PRESENT-PARENT')
            . self::glucoseResultSegment('300');

        $this->receive($hl7, false, 'R');

        $this->assertSame(3, $this->orderCount(self::FIRST_PUBPID), 'The child must not create an order');
        $this->assertSame(['100', '300'], $this->resultsOnOrder($parentOrderId), 'The present parent overrides the child OBR-2');
        $this->assertSame([], $this->resultsOnOrder($childOrderId), 'The child must not file on its OBR-2 when the parent is present');
    }

    #[Test]
    public function legacyOrderFoundThroughControlIdIsNotBackfilled(): void
    {
        $this->receive($this->message('Firstaccession', '19700101', 'M', '110'));

        $row = $this->orderRow($this->existingOrderId);
        $this->assertNull($row['placer_order_number']);
        $this->assertNull($row['filler_order_number']);
        $this->assertNull($row['patient_account_number']);
    }

    /**
     * @return list<string> the non-fatal messages the receiver logged
     */
    private function receive(string $hl7, bool $dryRun = false, string $direction = 'R'): array
    {
        $matchRequests = [];
        $response = receive_hl7_results($hl7, $matchRequests, $this->labId, $direction, $dryRun);
        $this->assertFalse($response['needmatch'], 'The patient in PID should match exactly one test patient');
        $this->assertArrayNotHasKey('fatal', $response, 'Receiving the message should not fail: ' . json_encode($response));
        $messages = $response['mssgs'];
        $this->assertIsList($messages);
        $this->assertContainsOnlyString($messages);
        return $messages;
    }

    /**
     * @param array<mixed> $response
     */
    private function messageText(array $response): string
    {
        $messages = $response['mssgs'];
        $this->assertIsList($messages);
        $this->assertContainsOnlyString($messages);
        return implode("\n", $messages);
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
        ?string $patientAccount = null,
        ?string $visitNumber = null,
        ?int $orderId = null,
        bool $pv1BeforePid = false,
    ): string {
        return self::messageHeader() . $this->patientGroup(
            $firstName,
            $dob,
            $sex,
            $glucose,
            $placer,
            $filler,
            $patientAccount,
            $visitNumber,
            $orderId,
            $pv1BeforePid
        );
    }

    private static function messageHeader(): string
    {
        return self::segment('MSH', [2 => 'LAB', 3 => 'LABFAC', 4 => 'EMR', 5 => 'CLINIC', 6 => '20261201120000', 8 => 'ORU^R01', 9 => 'MSG0001', 10 => 'P', 11 => '2.3'], 1) . chr(13);
    }

    /**
     * One PID/PV1/ORC/OBR/OBX group. A message can repeat it for each patient.
     */
    private function patientGroup(
        string $firstName,
        string $dob,
        string $sex,
        string $glucose,
        string $placer = self::ACCESSION,
        string $filler = self::FIRST_FILLER,
        ?string $patientAccount = null,
        ?string $visitNumber = null,
        ?int $orderId = null,
        bool $pv1BeforePid = false,
    ): string {
        $pid = self::segment('PID', [1 => '1', 5 => self::LAST_NAME . '^' . $firstName, 7 => $dob, 8 => $sex, 18 => $patientAccount ?? ''], 20);
        $pv1 = $visitNumber !== null
            ? self::segment('PV1', [1 => '1', 19 => $visitNumber], 19)
            : null;

        $segments = [];
        if ($pv1BeforePid && $pv1 !== null) {
            $segments[] = $pv1;
        }
        $segments[] = $pid;
        if (!$pv1BeforePid && $pv1 !== null) {
            $segments[] = $pv1;
        }
        if ($orderId !== null) {
            $segments[] = self::segment('ORC', [1 => 'RE', 2 => (string) $orderId], 2);
        }
        $segments[] = self::segment('OBR', [1 => '1', 2 => $placer, 3 => $filler, 4 => '80053^Comprehensive Metabolic Panel', 7 => '20261201080000', 22 => '20261201110000', 25 => 'F'], 30);
        $segments[] = self::segment('OBX', [1 => '1', 2 => 'NM', 3 => '2345-7^Glucose', 5 => $glucose, 6 => 'mg/dL', 7 => '70-99', 8 => 'N', 11 => 'F'], 25);
        return implode(chr(13), $segments) . chr(13);
    }

    private static function childObrSegment(
        int $setId,
        string $placer,
        string $filler,
        string $parentFiller,
    ): string {
        return self::segment('OBR', [
            1 => (string) $setId,
            2 => $placer,
            3 => $filler,
            4 => '2345-7^Glucose',
            7 => '20261201080000',
            22 => '20261201110000',
            25 => 'F',
            26 => '1^1',
            29 => '1^' . $parentFiller,
        ], 30) . chr(13);
    }

    private static function glucoseResultSegment(string $value): string
    {
        return self::segment('OBX', [
            1 => '1',
            2 => 'NM',
            3 => '2345-7^Glucose',
            5 => $value,
            6 => 'mg/dL',
            7 => '70-99',
            8 => 'N',
            11 => 'F',
        ], 25) . chr(13);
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

    private function insertOrder(
        string $pubpid,
        string $controlId,
        ?string $externalId = null,
        ?string $placerOrderNumber = null,
        ?string $fillerOrderNumber = null,
        ?string $patientAccountNumber = null,
        int $encounterId = 0,
    ): int {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO procedure_order (
                patient_id, lab_id, control_id, external_id, placer_order_number,
                filler_order_number, patient_account_number, encounter_id, date_ordered
            )
            SELECT
                pid,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?
            FROM patient_data
            WHERE pubpid = ?
            SQL,
            [
                $this->labId,
                $controlId,
                $externalId,
                $placerOrderNumber,
                $fillerOrderNumber,
                $patientAccountNumber,
                $encounterId,
                '2026-11-01 09:00:00',
                $pubpid,
            ]
        );
    }

    /**
     * @return array<mixed>
     */
    private function orderRow(int $orderId): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT * FROM procedure_order WHERE procedure_order_id = ?',
            [$orderId]
        );
        $this->assertIsArray($row);
        return $row;
    }

    private function orderIdForFiller(string $pubpid, string $filler): int
    {
        $orderId = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT po.procedure_order_id FROM procedure_order AS po
            JOIN patient_data AS pd ON po.patient_id = pd.pid
            WHERE pd.pubpid = ? AND po.filler_order_number = ?
            ORDER BY po.procedure_order_id DESC LIMIT 1
            SQL,
            'procedure_order_id',
            [$pubpid, $filler]
        );
        $this->assertIsInt($orderId);
        return $orderId;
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
