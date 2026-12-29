<?php

/**
 * What a statements page does after a run: write the batch, send it on, and the biller's message.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Billing\Statement\StatementEnvelopeDocuments;
use OpenEMR\Billing\Statement\StatementRun;
use OpenEMR\Billing\Statement\StatementRunHandler;
use OpenEMR\Billing\Statement\StatementRunOnce;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StatementRunHandlerTest extends TestCase
{
    private const TODAY = '2026-11-02';

    private string $batchFile;
    private HandlerTestSteps $steps;
    private RecordingStatementOutput $output;

    private bool $translationWas;

    protected function setUp(): void
    {
        // The messages go through xl(); with translation off it needs no database.
        $this->translationWas = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $file = tempnam(sys_get_temp_dir(), 'stmt');
        $this->assertIsString($file);
        $this->batchFile = $file;
        $this->steps = new HandlerTestSteps();
        $this->output = new RecordingStatementOutput();
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWas);
        @unlink($this->batchFile);
    }

    public function testAPrintRunPrintsTheBatchAndCountsTheStatements(): void
    {
        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Print);

        $this->assertSame('Now printing 2 statements and updating invoices.', $message);
        $this->assertSame('statement 1|statement 2|', file_get_contents($this->batchFile));
        $this->assertSame([['print', $this->batchFile]], $this->output->calls);
        $this->assertSame([[11], [21]], $this->steps->recorded);
    }

    public function testAFailedPrintSaysSoAndWhereTheStatementsAre(): void
    {
        $this->output->printWorks = false;

        $message = $this->handle([self::invoice(1, 11)], StatementDelivery::Print);

        $this->assertSame('Printing failed; the details are in the error log. The statements are in '
            . $this->batchFile . '. The invoices were updated.', $message);
        $this->assertSame([[11]], $this->steps->recorded);
    }

    public function testAFailedPrintWithoutUpdateLeavesOutTheInvoices(): void
    {
        $this->output->printWorks = false;
        $this->steps->emptyFor = [2];

        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Print, withoutUpdate: true);

        $this->assertSame('Printing failed; the details are in the error log. The statements are in ' . $this->batchFile
            . '. No statement for Ann Patient2: the amount due does not meet the minimum amount to print set in Globals.', $message);
    }

    public function testWithoutUpdateSaysTheInvoicesWontBeUpdated(): void
    {
        $message = $this->handle([self::invoice(1, 11)], StatementDelivery::Print, withoutUpdate: true);

        $this->assertSame('Now printing 1 statements; invoices will not be updated.', $message);
        $this->assertSame([], $this->steps->recorded);
    }

    public function testTestModePrintsAndRecordsNothing(): void
    {
        $message = $this->handle([self::invoice(1, 11)], StatementDelivery::Print, test: true);

        $this->assertSame('Printing skipped; see test output in ' . $this->batchFile, $message);
        $this->assertSame([], $this->output->calls);
        $this->assertSame([], $this->steps->recorded);
    }

    public function testDownloadsHandTheBatchOn(): void
    {
        foreach ([StatementDelivery::Download, StatementDelivery::Pdf] as $delivery) {
            try {
                $this->handle([self::invoice(1, 11)], $delivery);
                $this->fail('a download ends the request');
            } catch (DownloadSent) {
            }
        }

        $this->assertSame([
            ['download', $this->batchFile],
            ['downloadPdf', $this->batchFile, ['firstName' => 'Ann', 'pid' => 1]],
        ], $this->output->calls);
    }

    public function testAPartialDownloadStillSendsTheFile(): void
    {
        $this->steps->addressFailsFor = [1];

        try {
            $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Download);
            $this->fail('a download ends the request');
        } catch (DownloadSent) {
        }

        $this->assertSame([['download', $this->batchFile]], $this->output->calls);
        $this->assertSame('statement 2|', file_get_contents($this->batchFile));
    }

    public function testADuePatientSkipStillDownloadsTheRest(): void
    {
        $this->steps->owed = [101 => -5.0];

        try {
            $this->handle(
                [self::invoice(1, 11, 101), self::invoice(2, 21)],
                StatementDelivery::Download,
                skipNothingDue: true,
            );
            $this->fail('a download ends the request');
        } catch (DownloadSent) {
        }

        $this->assertSame([['download', $this->batchFile]], $this->output->calls);
        $this->assertSame('statement 2|', file_get_contents($this->batchFile));
    }

    public function testPerRunPathKeepsAWindowsDirectoryDotOutOfTheExtension(): void
    {
        $path = StatementRunHandler::perRunPath('C:\billing.v1\statements', 'abc123');
        $this->assertSame('C:\billing.v1\statements-abc123', $path);
    }

    public function testPerRunPathCapsLongRunIdToSafeFilenameLength(): void
    {
        $longId = str_repeat('a1b2c3d4', 40); // 320 chars > NAME_MAX (255)
        $path = StatementRunHandler::perRunPath('/tmp/openemr_statements.txt', $longId);
        $this->assertLessThanOrEqual(255, strlen(basename($path)));
        $this->assertSame('/tmp/openemr_statements-' . substr($longId, 0, 64) . '.txt', $path);
    }

    public function testPerRunPathShortensALongStemAndKeepsTheRunId(): void
    {
        $runId = str_repeat('ab', 16);
        $stem = str_repeat('s', 230);

        $this->assertSame('/tmp/' . str_repeat('s', 218) . '-' . $runId . '.txt', StatementRunHandler::perRunPath('/tmp/' . $stem . '.txt', $runId));
        $this->assertSame('C:\billing\\' . str_repeat('s', 222) . '-' . $runId, StatementRunHandler::perRunPath('C:\billing\\' . $stem, $runId));

        $odd = basename(StatementRunHandler::perRunPath('/tmp/a.' . str_repeat('x', 250), $runId));
        $this->assertSame(255, strlen($odd));
        $this->assertStringEndsWith('-' . $runId, $odd);

        $wide = basename(StatementRunHandler::perRunPath('/tmp/a' . str_repeat('é', 120) . '.pdf', $runId));
        $this->assertLessThanOrEqual(255, strlen($wide));
        $this->assertTrue(mb_check_encoding($wide, 'UTF-8'));
    }

    public function testOverlappingRunsWithDifferentRunIdsWriteDistinctBatchFiles(): void
    {
        $pathA = StatementRunHandler::perRunPath($this->batchFile . '.txt', 'run-alpha-1');
        $pathB = StatementRunHandler::perRunPath($this->batchFile . '.txt', 'run-beta-2');
        $this->assertNotSame($pathA, $pathB);
        $this->assertStringEndsWith('-run-alpha-1.txt', $pathA);
        $this->assertStringEndsWith('-run-beta-2.txt', $pathB);

        try {
            $handlerA = new StatementRunHandler(new StatementRun($this->steps, new NullLogger()), $this->output, $pathA);
            $handlerB = new StatementRunHandler(new StatementRun($this->steps, new NullLogger()), $this->output, $pathB);
            $handlerA->handle([self::invoice(1, 11)], StatementDelivery::Print, false, false, false, self::TODAY);
            $handlerB->handle([self::invoice(2, 21)], StatementDelivery::Print, false, false, false, self::TODAY);

            $this->assertSame('statement 1|', file_get_contents($pathA));
            $this->assertSame('statement 2|', file_get_contents($pathB));
        } finally {
            @unlink($pathA);
            @unlink($pathB);
        }
    }

    #[RunInSeparateProcess]
    public function testRefusedBadGeometryRunDoesNotConsumeRunId(): void
    {
        require_once __DIR__ . '/fixtures/StatementSiteTemplate.php';
        $bag = OEGlobalsBag::getInstance();
        $priorProfile = $bag->has('statement_envelope') ? $bag->get('statement_envelope') : null;
        $priorHeight = $bag->has('statement_envelope_height') ? $bag->get('statement_envelope_height') : null;
        $session = new Session(new MockArraySessionStorage());
        $runOnce = new StatementRunOnce($session, static function (array $ids) use ($session): void {
            $session->set('statement_runs_done', $ids);
        });
        $runId = StatementRunOnce::newId();
        $admit = static fn(): ?string => StatementRunHandler::admissionRefusal(true, StatementDelivery::Print, $runOnce, $runId);

        try {
            $bag->set('statement_envelope', 'custom');
            $bag->set('statement_envelope_height', '0');

            $refused = StatementEnvelopeDocuments::refusalMessage(StatementDelivery::Print);
            $this->assertNotNull($refused);
            $this->assertSame($refused, $admit());

            // Because refusal is checked before claim(), the same run id goes through once.
            $bag->set('statement_envelope', '');
            $this->assertSame('No invoices were checked.', StatementRunHandler::admissionRefusal(false, StatementDelivery::Print, $runOnce, $runId));
            $this->assertNull($admit());
            $message = $this->handle([self::invoice(1, 11)], StatementDelivery::Print);
            $this->assertSame('Now printing 1 statements and updating invoices.', $message);
            $this->assertSame('These statements were already sent. Search again to send more.', $admit());
        } finally {
            if ($priorProfile === null) {
                $bag->remove('statement_envelope');
            } else {
                $bag->set('statement_envelope', $priorProfile);
            }
            if ($priorHeight === null) {
                $bag->remove('statement_envelope_height');
            } else {
                $bag->set('statement_envelope_height', $priorHeight);
            }
        }
    }

    public function testAPrintRunNamesAnAddressThatDidNotFit(): void
    {
        $this->steps->addressFailsFor = [1];

        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Print);

        $this->assertStringContainsString('Now printing 1', $message);
        $this->assertStringContainsString('Ann Patient1: the address does not fit the envelope window.', $message);
    }

    public function testAnEmailRunDoesNotSkipAWindowAddress(): void
    {
        $this->steps->addressFailsFor = [1];

        $message = $this->handle([self::invoice(1, 11)], StatementDelivery::Email);

        $this->assertSame('Emailed 1 statements and updating invoices.', $message);
    }

    public function testAPrintRunNamesThePatientsLeftWithNothingDue(): void
    {
        $this->steps->owed = [101 => -5.0];

        $message = $this->handle([self::invoice(1, 11, 101), self::invoice(2, 21)], StatementDelivery::Print, skipNothingDue: true);

        $this->assertSame('Now printing 1 statements and updating invoices. No statement for Ann Patient1: nothing is due after their credits.', $message);
    }

    public function testWhenEveryPatientHasNothingDueNothingIsSentOn(): void
    {
        $this->steps->owed = [101 => -5.0];

        $message = $this->handle([self::invoice(1, 11, 101)], StatementDelivery::Download, skipNothingDue: true);

        $this->assertSame('No statement for Ann Patient1: nothing is due after their credits.', $message);
        $this->assertSame([], $this->output->calls);
        $this->assertSame('', file_get_contents($this->batchFile));
    }

    public function testAPrintRunNamesThePatientsUnderThePrintMinimum(): void
    {
        $this->steps->emptyFor = [1];

        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Print);

        $this->assertSame('Now printing 1 statements and updating invoices. No statement for Ann Patient1: the amount due does not meet the minimum amount to print set in Globals.', $message);
        $this->assertSame('statement 2|', file_get_contents($this->batchFile));
    }

    public function testWhenEveryPatientIsUnderThePrintMinimumNothingIsSentOn(): void
    {
        $this->steps->owed = [101 => -5.0];
        $this->steps->emptyFor = [2];

        $message = $this->handle([self::invoice(1, 11, 101), self::invoice(2, 21)], StatementDelivery::Pdf, skipNothingDue: true);

        $this->assertSame('No statement for Ann Patient1: nothing is due after their credits. No statement for Ann Patient2: the amount due does not meet the minimum amount to print set in Globals.', $message);
        $this->assertSame([], $this->output->calls);
    }

    public function testAnEmailRunOnlyEmailsAndListsItsFailures(): void
    {
        $this->steps->emailFailsFor = [1];

        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21), self::invoice(3, 31)], StatementDelivery::Email);

        $this->assertSame('Emailed 2 statements and updating invoices. Not emailed: Ann Patient1: Patient email address is invalid.', $message);
        $this->assertSame([], $this->output->calls, 'nothing goes to the printer');
        $this->assertSame([[21], [31]], $this->steps->recorded);
    }

    public function testAnEmailRunWithNoFailures(): void
    {
        $this->assertSame('Emailed 1 statements and updating invoices.', $this->handle([self::invoice(1, 11)], StatementDelivery::Email));
        $this->assertSame(
            'Emailed 1 statements; invoices will not be updated.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Email, withoutUpdate: true)
        );
    }

    public function testAnEmailRunWhereNothingWentOut(): void
    {
        $this->steps->emailFailsFor = [1];
        $this->steps->emptyFor = [2];

        $message = $this->handle([self::invoice(1, 11), self::invoice(2, 21)], StatementDelivery::Email);

        $this->assertSame('Not emailed: Ann Patient1: Patient email address is invalid.'
            . ' No statement for Ann Patient2: the amount due does not meet the minimum amount to print set in Globals.', $message);
        $this->assertSame([], $this->steps->recorded);
    }

    public function testAPortalRun(): void
    {
        $this->assertSame('Sending Invoice to Patient Portal Completed', $this->handle([self::invoice(1, 11)], StatementDelivery::Portal));

        $this->steps->portalAuthorized = false;
        $this->assertSame('Notification FAILED: Not Portal Authorized', $this->handle([self::invoice(1, 11)], StatementDelivery::Portal));

        $this->steps->portalAuthorized = true;
        $this->steps->portalFails = true;
        $this->assertSame('Notification FAILED', $this->handle([self::invoice(1, 11)], StatementDelivery::Portal));
        $this->assertSame([], $this->output->calls);
    }

    /**
     * Portal statements are not printed, so a blank Custom envelope must not stop them.
     */
    #[RunInSeparateProcess]
    public function testABadCustomEnvelopeStopsPrintAndNotThePortal(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        $bag = OEGlobalsBag::getInstance();
        $bag->set('statement_envelope', 'custom');
        foreach (
            [
                'statement_env_height',
                'statement_env_return_left',
                'statement_env_return_bottom',
                'statement_env_return_width',
                'statement_env_return_height',
                'statement_env_to_left',
                'statement_env_to_bottom',
                'statement_env_to_width',
                'statement_env_to_height',
            ] as $key
        ) {
            $bag->set($key, '');
        }

        $this->assertSame(
            'Sending Invoice to Patient Portal Completed',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Portal)
        );
        $this->assertSame(
            'Emailed 1 statements and updating invoices.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Email)
        );
        $this->assertSame(
            'The custom envelope measurements are blank or do not fit the page. No statements were printed.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Print)
        );
        $this->assertSame(
            'The custom envelope measurements are blank or do not fit the page. No statements were downloaded.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Download)
        );
        $this->assertSame(
            'The custom envelope measurements are blank or do not fit the page. No statements were saved as PDF.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Pdf)
        );
        $this->assertSame([[11], [11]], $this->steps->recorded);
    }

    /**
     * A #9 fold is taller than the envelope on A4, so the message names that preset.
     */
    #[RunInSeparateProcess]
    public function testAHash9EnvelopeOnA4NamesThePaper(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        $bag = OEGlobalsBag::getInstance();
        $bag->set('statement_envelope', 'hash9');
        $bag->set('pdf_size', 'A4');

        $this->assertSame(
            'The paper is too tall for a US #9 envelope. No statements were printed.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Print)
        );
    }

    /**
     * A #9 fold does not fit on A5 because the panel is shorter than the envelope.
     */
    #[RunInSeparateProcess]
    public function testAHash9EnvelopeOnA5NamesTheShortPaper(): void
    {
        require __DIR__ . '/fixtures/StatementSiteTemplate.php';
        $bag = OEGlobalsBag::getInstance();
        $bag->set('statement_envelope', 'hash9');
        $bag->set('pdf_size', 'A5');

        $this->assertSame(
            'The paper is too short for a US #9 envelope. No statements were printed.',
            $this->handle([self::invoice(1, 11)], StatementDelivery::Print)
        );
    }


    public function testLastPrintFailedTracksFailureAndResetsOnSuccess(): void
    {
        $handler = new StatementRunHandler(new StatementRun($this->steps, new NullLogger()), $this->output, $this->batchFile);
        $this->output->printWorks = false;
        $handler->handle([self::invoice(1, 11)], StatementDelivery::Print, false, false, true, self::TODAY);
        $this->assertTrue($handler->lastPrintFailed());

        $this->output->printWorks = true;
        $handler->handle([self::invoice(1, 11)], StatementDelivery::Print, false, false, true, self::TODAY);
        $this->assertFalse($handler->lastPrintFailed());
    }

    /**
     * @param list<array<string, mixed>> $invoices
     */
    private function handle(
        array $invoices,
        StatementDelivery $delivery,
        bool $withoutUpdate = false,
        bool $test = false,
        bool $skipNothingDue = false,
    ): string {
        $handler = new StatementRunHandler(new StatementRun($this->steps, new NullLogger()), $this->output, $this->batchFile);
        return $handler->handle($invoices, $delivery, $withoutUpdate, $test, $skipNothingDue, self::TODAY);
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoice(int $pid, int $id, ?int $encounter = null): array
    {
        return [
            'id' => $id, 'date' => '2026-09-01 00:00:00', 'pid' => $pid, 'encounter' => $encounter ?? $id * 10,
            'stmt_count' => 0, 'last_level_billed' => 1, 'last_level_closed' => 1, 'enc_billing_note' => '',
            'provider_id' => 1, 'fname' => 'Ann', 'mname' => '', 'lname' => 'Patient' . $pid,
            'street' => '', 'street_line_2' => '', 'city' => '', 'state' => '', 'postal_code' => '',
            'pat_billing_note' => '', 'guardiansname' => '', 'guardianaddress' => '', 'guardiancity' => '',
            'guardianstate' => '', 'guardianpostalcode' => '',
        ];
    }
}
