<?php

/**
 * A statement run as a page asks for it: run, write the batch, send it on, and
 * say what happened.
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

namespace OpenEMR\Billing\Statement;

use Composer\Pcre\Preg;

final class StatementRunHandler
{
    /** Longest file name, in bytes, that common file systems accept. */
    private const MAX_NAME_BYTES = 255;

    /**
     * Derive a per-run batch or PDF filename so concurrent statement runs do not
     * overwrite each other's temporary file between write and read/download.
     */
    public static function perRunPath(string $basePath, string $runId): string
    {
        $safeId = substr(Preg::replace('/[^A-Za-z0-9_-]/', '', $runId), 0, 64);
        if ($safeId === '') {
            return $basePath;
        }
        $dot = strrpos($basePath, '.');
        $slash = strrpos($basePath, '/');
        $backslash = strrpos($basePath, '\\');
        if ($backslash !== false && ($slash === false || $backslash > $slash)) {
            $slash = $backslash;
        }
        $start = $slash === false ? 0 : $slash + 1;
        $directory = substr($basePath, 0, $start);
        $stem = substr($basePath, $start);
        $extension = '';
        if ($dot !== false && $dot >= $start) {
            $stem = substr($basePath, $start, $dot - $start);
            $extension = substr($basePath, $dot);
        }
        $room = self::MAX_NAME_BYTES - strlen($safeId) - 1;
        if (strlen($extension) > $room) {
            // Too long to be an extension: treat it as part of the name.
            $stem .= $extension;
            $extension = '';
        }
        $room -= strlen($extension);
        if (strlen($stem) > $room) {
            // Shorten the stem, never the run id that keeps runs apart.
            $stem = mb_check_encoding($stem, 'UTF-8') ? mb_strcut($stem, 0, $room, 'UTF-8') : substr($stem, 0, $room);
        }

        return $directory . $stem . '-' . $safeId . $extension;
    }

    /**
     * Why the page must not start this run, or null once the run id is claimed.
     * A refused run leaves its id unclaimed, so it can be sent again.
     */
    public static function admissionRefusal(bool $hasInvoices, StatementDelivery $delivery, StatementRunOnce $runOnce, string $runId): ?string
    {
        if (!$hasInvoices) {
            return xl('No invoices were checked.');
        }
        // Portal and email are read on screen, not in an envelope window.
        if ($delivery !== StatementDelivery::Portal && $delivery !== StatementDelivery::Email) {
            $refused = StatementEnvelopeDocuments::refusalMessage($delivery);
            if ($refused !== null) {
                return $refused;
            }
        }
        if (!$runOnce->claim($runId)) {
            // A refresh or Back resubmitted a run that was already done.
            return xl('These statements were already sent. Search again to send more.');
        }

        return null;
    }

    private bool $lastPrintFailed = false;

    /**
     * @param string $batchFile where the batch is written ($STMT_TEMP_FILE in the site's statement.inc.php)
     */
    public function __construct(private readonly StatementRun $run, private readonly StatementOutput $output, private readonly string $batchFile)
    {
    }

    public function lastPrintFailed(): bool
    {
        return $this->lastPrintFailed;
    }

    /**
     * A complete download hands the file to the browser and ends the request.
     * A run that skipped someone still downloads the statements that were
     * written. A print names who was left out. The file path is not shown.
     * Otherwise this returns the message for the biller ('' for none).
     *
     * @param list<array<string, mixed>> $invoices StatementInvoices::forRun() for the checked invoices
     * @param bool $withoutUpdate don't count the invoices as statemented
     * @param bool $test the page's test mode: nothing is recorded or printed
     * @param bool $skipNothingDue a Due Pt run: send nothing to a patient whose credits leave nothing due
     * @param string $today Y-m-d
     */
    public function handle(array $invoices, StatementDelivery $delivery, bool $withoutUpdate, bool $test, bool $skipNothingDue, string $today): string
    {
        $this->lastPrintFailed = false;
        if (class_exists('StatementSiteTemplate')) {
            $reflection = new \ReflectionClass('StatementSiteTemplate');
            if ($reflection->hasMethod('reset')) {
                $reflection->getMethod('reset')->invoke(null);
            }
        }
        // Portal and email are read on screen, not in an envelope window.
        if ($delivery !== StatementDelivery::Portal && $delivery !== StatementDelivery::Email) {
            $refused = StatementEnvelopeDocuments::refusalMessage($delivery);
            if ($refused !== null) {
                return $refused;
            }
        }

        $result = $this->run->run($invoices, $delivery, !$test && !$withoutUpdate, $skipNothingDue, $today);
        if (!is_file($this->batchFile)) {
            touch($this->batchFile);
        }
        if (is_file($this->batchFile)) {
            chmod($this->batchFile, 0600);
        }
        file_put_contents($this->batchFile, $result->output);
        if (is_file($this->batchFile)) {
            chmod($this->batchFile, 0600);
        }

        // Patients who got no statement: nothing due after their credits, or under the print minimum.
        $skipped = $result->skippedNothingDue === [] ? '' : xl('No statement for') . ' ' . implode(', ', $result->skippedNothingDue)
            . ': ' . xl('nothing is due after their credits.');
        if ($result->skippedBelowMinimum !== []) {
            $skipped = self::join($skipped, xl('No statement for') . ' ' . implode(', ', $result->skippedBelowMinimum)
                . ': ' . xl('the amount due does not meet the minimum amount to print set in Globals.'));
        }
        if ($result->skippedAddress !== []) {
            $skipped = self::join($skipped, xl('No statement for') . ' ' . implode(', ', $result->skippedAddress)
                . ': ' . xl('the address does not fit the envelope window.'));
        }

        if ($delivery === StatementDelivery::Portal) {
            return match ($result->portalError) {
                StatementRunResult::PORTAL_NOT_AUTHORIZED => xl('Notification FAILED: Not Portal Authorized'),
                StatementRunResult::PORTAL_FAILED => xl('Notification FAILED'),
                default => xl('Sending Invoice to Patient Portal Completed'),
            };
        }
        if ($delivery === StatementDelivery::Email) {
            // An email run only emails; nothing goes to the printer.
            $notEmailed = $result->emailFailures === [] ? '' : xl('Not emailed') . ': ' . implode('; ', $result->emailFailures) . '.';
            $emailed = $result->statementsWritten === 0 && ($notEmailed !== '' || $skipped !== '') ? '' : xl('Emailed') . ' '
                . $result->statementsWritten . ' ' . self::invoiceUpdate($withoutUpdate, $test);
            return self::join($emailed, $notEmailed, $skipped);
        }
        if ($result->statementsWritten === 0 && $skipped !== '') {
            // Every checked patient was skipped: say so rather than hand back an empty file.
            return $skipped;
        }
        return match ($delivery) {
            StatementDelivery::Download => $this->output->download($this->batchFile),
            StatementDelivery::Pdf => $this->output->downloadPdf($this->batchFile, $result->onlyPatient),
            StatementDelivery::Print => $this->print($result->statementsWritten, $withoutUpdate, $test, $skipped),
        };
    }

    private function print(int $written, bool $withoutUpdate, bool $test, string $skipped): string
    {
        if ($test) {
            return self::join(xl('Printing skipped; see test output in') . ' ' . $this->batchFile, $skipped);
        }
        if (!$this->output->print($this->batchFile)) {
            $this->lastPrintFailed = true;
            // The run already wrote the batch, and updated the invoices unless told not to.
            return self::join(
                xl('Printing failed; the details are in the error log.') . ' ' . xl('The statements are in') . ' ' . $this->batchFile . '.'
                . ($withoutUpdate ? '' : ' ' . xl('The invoices were updated.')),
                $skipped
            );
        }
        return self::join(xl('Now printing') . ' ' . $written . ' ' . self::invoiceUpdate($withoutUpdate, $test), $skipped);
    }

    private static function invoiceUpdate(bool $withoutUpdate, bool $test): string
    {
        return $withoutUpdate || $test ? xl('statements; invoices will not be updated.') : xl('statements and updating invoices.');
    }

    private static function join(string ...$parts): string
    {
        return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
    }
}
