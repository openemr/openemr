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
use OpenEMR\Services\Storage\CacheDirectory;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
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
    ) {
    }

    public function download(string $batchFile): never
    {
        if ($this->htmlStatements || !is_file($batchFile)) {
            self::send($batchFile);
        }
        $raw = file_get_contents($batchFile);
        if (!is_string($raw) || !str_contains($raw, "\x1e")) {
            self::send($batchFile);
        }
        self::sendBody(self::textDownloadBody($raw), basename($batchFile));
    }

    public function downloadPdf(string $batchFile, ?array $onlyPatient): never
    {
        $safeName = $onlyPatient === null ? '' : convert_safe_file_dir_name($onlyPatient['firstName']);
        $pdfFile = $onlyPatient === null
            ? $this->pdfFile
            : $this->temporaryDir . '/Stmt_' . $safeName . '_' . $onlyPatient['pid'] . '.pdf';
        $batch = file_get_contents($batchFile);
        $batch = $batch === false ? '' : $batch;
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
        self::send($pdfFile);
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
        $printFile = $batchFile;
        $remove = null;
        if (!$this->htmlStatements) {
            $raw = is_file($batchFile) ? file_get_contents($batchFile) : false;
            if (is_string($raw) && str_contains($raw, "\x1e")) {
                $remove = $this->writeCleanCopy(StatementEnvelope::stripTextBatchMarks($raw), 'stmt-print-');
                if ($remove === null) {
                    $this->logger->error('Statements not printed: the print copy could not be written');
                    return false;
                }
                $printFile = $remove;
            }
        }
        $process = new Process([...$words, $printFile]);
        try {
            $process->run();
        } catch (ProcessException $e) {
            $this->logger->error('Statements not printed: the print command could not run', ['command' => $words[0], 'exception' => $e]);
            return false;
        } finally {
            if (is_string($remove) && is_file($remove)) {
                unlink($remove);
            }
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
     * page uses the configured paper and no margin. A stock page, including
     * one whose return address did not fit the window, uses letter paper
     * and the stock margins. A mixed batch keeps each page on its own paper.
     */
    private static function textPdf(string $batch): string
    {
        $pieces = Preg::split("/\014/", $batch);
        $pages = [];
        $windowed = [];
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            $flag = StatementEnvelope::textPageWindowed($piece);
            $pages[] = StatementEnvelope::stripTextPageMark($piece);
            $windowed[] = $flag;
        }
        if ($pages === []) {
            return self::drawTextPdf([], false);
        }
        $known = array_values(array_filter(
            $windowed,
            static fn (?bool $flag): bool => $flag !== null,
        ));
        $uniform = $known === [] || count(array_unique($known, SORT_REGULAR)) === 1;
        if ($uniform) {
            $useWindow = $known[0] ?? StatementEnvelopeDocuments::textMarginsAreZero();

            return self::drawTextPdf($pages, $useWindow);
        }

        return self::drawMixedTextPdf($pages, $windowed);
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

    /**
     * @param list<string> $pages
     * @param list<bool|null> $windowed
     */
    private static function drawMixedTextPdf(array $pages, array $windowed): string
    {
        $firstWindow = ($windowed[0] ?? false) === true;
        $pdf = new Mpdf(self::textMpdfConfig($firstWindow));
        foreach ($pages as $index => $page) {
            $useWindow = ($windowed[$index] ?? false) === true;
            if ($index > 0) {
                $pdf->AddPageByArray(self::textMpdfPage($useWindow));
            }
            $pdf->WriteHTML(self::textPageHtml($page, $useWindow));
        }
        $binary = $pdf->Output('', 'S');
        if (!is_string($binary)) {
            throw new \RuntimeException('The statement PDF was not produced.');
        }

        return $binary;
    }

    /**
     * @return array<string, mixed>
     */
    private static function textMpdfConfig(bool $windowed): array
    {
        $page = self::textMpdfPage($windowed);

        return [
            'mode' => 'utf-8',
            'format' => $page['sheet-size'],
            'margin_left' => $page['margin-left'],
            'margin_right' => $page['margin-right'],
            'margin_top' => $page['margin-top'],
            'margin_bottom' => $page['margin-bottom'],
            'tempDir' => (new CacheDirectory())->for('openemr-mpdf'),
        ];
    }

    /**
     * @return array<string, float|string>
     */
    private static function textMpdfPage(bool $windowed): array
    {
        if ($windowed) {
            return [
                'orientation' => 'P',
                'sheet-size' => self::mpdfPaper(StatementEnvelope::sheetFormat()),
                'margin-left' => 0.0,
                'margin-right' => 0.0,
                'margin-top' => 0.0,
                'margin-bottom' => 0.0,
            ];
        }
        $mm = static fn (float $pt): float => $pt * 25.4 / 72.0;

        return [
            'orientation' => 'P',
            'sheet-size' => 'Letter',
            'margin-top' => $mm(45.0),
            'margin-bottom' => $mm(9.0),
            'margin-left' => $mm(36.0),
            'margin-right' => $mm(10.0),
        ];
    }

    private static function mpdfPaper(string $paper): string
    {
        return StatementEnvelope::mpdfFormatName($paper);
    }

    private static function textPageHtml(string $page, bool $windowed): string
    {
        $html = '';
        $lines = Preg::split("/\r\n|\n|\r/", $page);
        if ($lines !== [] && $lines[array_key_last($lines)] === '') {
            array_pop($lines);
        }
        if ($windowed) {
            $columns = StatementEnvelope::textPageColumns();
            $wrapped = [];
            foreach ($lines as $line) {
                foreach (StatementEnvelope::plainTextLines($line, $columns) as $piece) {
                    $wrapped[] = $piece;
                }
            }
            $lines = $wrapped;
        }
        $last = array_key_last($lines);
        foreach ($lines as $index => $line) {
            $escaped = str_replace(' ', '&#160;', htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $bold = stristr($line, 'REMIT TO') !== false
                || stristr($line, 'Visit Date') !== false
                || stristr($line, 'Future Appointments') !== false
                || stristr($line, 'Current') !== false;
            $html .= $bold ? '<b>' . $escaped . '</b>' : $escaped;
            // A break after the last line is another line. On a full sheet it opens a blank page.
            if ($index !== $last) {
                $html .= '<br />';
            }
        }

        $leading = '12pt';

        return '<div style="font-family: ccourier; font-size: 12pt; line-height: ' . $leading . ';">' . $html . '</div>';
    }

    /**
     * Where text starts on a page: its height less the top margin.
     */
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

    /**
     * A cleaned copy of the batch. The original file stays marked.
     *
     * The site temporary directory is tried first. The process temporary
     * directory is the fallback. A failed write is removed, including a
     * partial file, and is not returned.
     */
    private function writeCleanCopy(string $cleaned, string $prefix): ?string
    {
        $dirs = [];
        if ($this->temporaryDir !== '') {
            $dirs[] = $this->temporaryDir;
        }
        $fallback = sys_get_temp_dir();
        if (!in_array($fallback, $dirs, true)) {
            $dirs[] = $fallback;
        }
        foreach ($dirs as $dir) {
            if (!is_dir($dir) || !is_writable($dir)) {
                continue;
            }
            // tempnam() creates the file exclusively with 0600 permissions.
            $copy = tempnam($dir, $prefix);
            if ($copy === false) {
                continue;
            }
            register_shutdown_function(static function () use ($copy): void {
                if (is_file($copy)) {
                    unlink($copy);
                }
            });
            if (file_put_contents($copy, $cleaned) === strlen($cleaned)) {
                return $copy;
            }
            if (is_file($copy)) {
                unlink($copy);
            }
        }

        return null;
    }

    /**
     * A text download does not keep the page marker, and it does not
     * write a second file to do that.
     */
    private static function textDownloadBody(string $raw): string
    {
        if (!str_contains($raw, "\x1e")) {
            return $raw;
        }

        return StatementEnvelope::stripTextBatchMarks($raw);
    }

    private static function send(string $file, ?string $downloadName = null): never
    {
        self::sendHeaders((int) filesize($file), $downloadName ?? basename($file));
        readfile($file);
        flush();
        exit;
    }

    private static function sendBody(string $body, string $filename): never
    {
        $response = new StreamedResponse(static function () use ($body): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                throw new \RuntimeException('The statement copy could not be written');
            }
            $written = fwrite($out, $body);
            fclose($out);
            if ($written === false || $written !== strlen($body)) {
                throw new \RuntimeException('The statement copy could not be written');
            }
        });
        $response->headers->set('Pragma', 'public');
        $response->headers->set('Expires', '0');
        $response->headers->set('Cache-Control', 'must-revalidate, post-check=0, pre-check=0');
        $response->headers->set('Content-Type', 'application/force-download');
        $response->headers->set('Content-Length', (string) strlen($body));
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename
        ));
        $response->headers->set('Content-Description', 'File Transfer');
        $response->send();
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
