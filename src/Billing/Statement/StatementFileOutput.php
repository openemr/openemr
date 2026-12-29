<?php

/**
 * Statement batches downloaded as text or PDF, or printed with the site's print command.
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
use Mpdf\Mpdf;
use OpenEMR\Billing\StatementEnvelope;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

final readonly class StatementFileOutput implements StatementOutput
{
    /**
     * @param string $pdfFile where a PDF batch is written ($STMT_TEMP_FILE_PDF in the site's statement.inc.php)
     * @param string $temporaryDir the temporary_files_dir global, for a PDF named after its patient
     * @param bool $htmlStatements statement_appearance is 1: the batch is HTML, made into a PDF with mPDF;
     *     otherwise it's fixed-width text, made into one with Cezpdf
     * @param string $printCommand OPENEMR_PRINT_COMMAND from the site's config.php
     */
    public function __construct(
        private string $pdfFile,
        private string $temporaryDir,
        private bool $htmlStatements,
        private bool $rightToLeft,
        private string $printCommand,
        private LoggerInterface $logger,
        private string $batchDownloadName = '',
        private string $pdfDownloadName = '',
    ) {
    }

    public function download(string $batchFile): never
    {
        self::send($batchFile, $this->batchDownloadName !== '' ? $this->batchDownloadName : null);
    }

    public function downloadPdf(string $batchFile, ?array $onlyPatient): never
    {
        $safeName = $onlyPatient === null ? '' : convert_safe_file_dir_name($onlyPatient['firstName']);
        $downloadName = $onlyPatient === null
            ? ($this->pdfDownloadName !== '' ? $this->pdfDownloadName : ($this->pdfFile !== '' ? basename($this->pdfFile) : 'openemr_statements.pdf'))
            : 'Stmt_' . $safeName . '_' . $onlyPatient['pid'] . '.pdf';
        $tempDir = $this->temporaryDir !== '' && is_dir($this->temporaryDir)
            ? rtrim($this->temporaryDir, '/\\')
            : sys_get_temp_dir();
        $pdfFile = $tempDir . '/stmt-' . bin2hex(random_bytes(8)) . '.pdf';
        try {
            $batch = file_get_contents($batchFile);
        } finally {
            if (is_file($batchFile)) {
                unlink($batchFile);
            }
        }
        $batch = $batch === false ? '' : $batch;
        if (!is_file($pdfFile)) {
            touch($pdfFile);
        }
        if (is_file($pdfFile)) {
            chmod($pdfFile, 0600);
        }
        try {
            if ($this->htmlStatements) {
                $pdf = new Mpdf(StatementEnvelopeDocuments::pdfConfig());
                if ($this->rightToLeft) {
                    $pdf->SetDirectionality('rtl');
                }
                $pdf->WriteHTML($batch);
                $pdf->Output($pdfFile, 'F');
            } else {
                file_put_contents($pdfFile, self::textPdf($batch));
            }
            if (is_file($pdfFile)) {
                chmod($pdfFile, 0600);
            }
            self::send($pdfFile, $downloadName);
        } catch (\Throwable $e) {
            if (is_file($pdfFile)) {
                unlink($pdfFile);
            }
            throw $e;
        }
    }

    /**
     * The print command is a command line, such as 'lpr -P HPLaserjet6P -o cpi=10': its
     * words become the program and its arguments, and the batch file is the last argument.
     * No shell runs it, so the file name can't be read as shell syntax.
     */
    public function print(string $batchFile): bool
    {
        $words = Preg::split('/\s+/', trim($this->printCommand), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === []) {
            $this->logger->error("Statements not printed: no print command is set (OPENEMR_PRINT_COMMAND in the site's config.php)");
            return false;
        }
        $process = new Process([...$words, $batchFile]);
        try {
            $process->run();
        } catch (ProcessException $e) {
            $this->logger->error('Statements not printed: the print command could not run', ['command' => $words[0], 'exception' => $e]);
            return false;
        }
        if ($process->isSuccessful()) {
            return true;
        }
        $this->logger->error('Statements not printed: the print command failed', [
            'command' => $words[0],
            'exitCode' => $process->getExitCode(),
            'stderr' => trim($process->getErrorOutput()),
        ]);
        return false;
    }

    /**
     * The text batch in Courier. A form feed starts a page. A windowed
     * run uses the configured paper and zero Cezpdf margins so the window
     * positions stay measured from the sheet corner.
     */
    private static function textPdf(string $batch): string
    {
        $pieces = Preg::split("/\014/", $batch);
        $pages = [];
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            $pages[] = $piece;
        }
        if ($pages === []) {
            return self::drawTextPdf([], false);
        }

        return self::drawTextPdf($pages, StatementEnvelopeDocuments::textMarginsAreZero());
    }

    /**
     * @param list<string> $pages
     */
    private static function drawTextPdf(array $pages, bool $windowed): string
    {
        $paper = $windowed ? (StatementEnvelope::textPaperBox() ?? 'LETTER') : 'LETTER';
        $pdf = new \Cezpdf($paper);
        if ($windowed) {
            $pdf->ezSetMargins(0, 0, 0, 0);
        } else {
            $pdf->ezSetMargins(45, 9, 36, 10);
        }
        $pdf->selectFont('Courier');
        $pdf->ezSetY(self::pageTop($pdf));
        if (!$windowed) {
            // The old 6pt step started this line 6pt higher.
            $pdf->ezSetDy(6);
        }
        $width = self::pageWidth($pdf);
        $columns = $width > 0.0 ? (int) floor($width / 7.2) : 0;
        foreach ($pages as $index => $page) {
            if ($index > 0) {
                $pdf->ezNewPage();
                $pdf->ezSetY(self::pageTop($pdf));
                if (!$windowed) {
                    $pdf->ezSetDy(6);
                }
            }
            $lines = Preg::split('/(?<=\n)/', $page);
            if ($lines !== [] && $lines[array_key_last($lines)] === '') {
                array_pop($lines);
            }
            foreach ($lines as $line) {
                $plain = rtrim(str_replace("\014", '', $line), "\r\n");
                $pieces = $windowed
                    ? StatementEnvelope::plainTextLines($plain, $columns)
                    : [$plain];
                foreach ($pieces as $piece) {
                    $bold = stristr($piece, 'REMIT TO') !== false
                        || stristr($piece, 'Visit Date') !== false
                        || stristr($piece, 'Future Appointments') !== false
                        || stristr($piece, 'Current') !== false;
                    // 12pt type on a 12pt step. The newline used to add the second half of that step.
                    $leading = 12;
                    $pdf->ezText($bold ? '<b>' . $piece . '</b>' : $piece, 12, ['justification' => 'left', 'leading' => $leading]);
                }
            }
        }

        return $pdf->ezOutput();
    }

    private static function pageTop(\Cezpdf $pdf): float
    {
        $page = $pdf->ez;
        $height = is_array($page) && is_numeric($page['pageHeight'] ?? null) ? (float) $page['pageHeight'] : 0.0;
        $margin = is_array($page) && is_numeric($page['topMargin'] ?? null) ? (float) $page['topMargin'] : 0.0;
        return $height - $margin;
    }

    private static function pageWidth(\Cezpdf $pdf): float
    {
        $page = $pdf->ez;
        $width = is_array($page) && is_numeric($page['pageWidth'] ?? null) ? (float) $page['pageWidth'] : 0.0;
        $left = is_array($page) && is_numeric($page['leftMargin'] ?? null) ? (float) $page['leftMargin'] : 0.0;
        $right = is_array($page) && is_numeric($page['rightMargin'] ?? null) ? (float) $page['rightMargin'] : 0.0;

        return max(0.0, $width - $left - $right);
    }

    private static function send(string $file, ?string $downloadName = null): never
    {
        // A client abort can end the request before finally runs.
        // Resolve the path now: some SAPIs reset the working directory before shutdown.
        $resolved = realpath($file) ?: $file;
        register_shutdown_function(static function () use ($resolved): void {
            if (is_file($resolved)) {
                unlink($resolved);
            }
        });
        try {
            self::sendHeaders((int) filesize($file), $downloadName ?? basename($file));
            readfile($file);
            flush();
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
        exit;
    }

    private static function sendHeaders(int $length, string $filename): void
    {
        header('Pragma: public');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Content-Type: application/force-download');
        header('Content-Length: ' . $length);
        header('Content-Disposition: attachment; filename=' . $filename);
        header('Content-Description: File Transfer');
    }
}
