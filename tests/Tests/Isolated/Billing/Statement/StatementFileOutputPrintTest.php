<?php

/**
 * Printing a statement batch with the site's print command.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementFileOutput;
use OpenEMR\Billing\StatementEnvelope;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class StatementFileOutputPrintTest extends TestCase
{
    private string $dir;
    private PrintTestLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new PrintTestLogger();
        $this->dir = sys_get_temp_dir() . '/stmt-print-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testACommandWithOptionsGetsTheBatchFileAsItsLastArgument(): void
    {
        // A batch file name a shell would split, to show it arrives as one argument.
        $batch = $this->dir . '/batch; $(id) *.txt';
        file_put_contents($batch, 'statement 1');
        // A stand-in for lpr that writes down its arguments, one per line.
        $script = $this->dir . '/print.sh';
        file_put_contents($script, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($this->dir . '/args') . "\n");
        chmod($script, 0700);

        $this->assertTrue($this->fileOutput($script . '  -P HPLaserjet6P   -o cpi=10')->print($batch));
        $this->assertSame("-P\nHPLaserjet6P\n-o\ncpi=10\n" . $batch . "\n", file_get_contents($this->dir . '/args'));
        $this->assertSame([], $this->logger->records);
    }

    public function testACommandThatFailsLogsItsErrorOutput(): void
    {
        $script = $this->dir . '/print.sh';
        file_put_contents($script, "#!/bin/sh\necho 'lpr: The printer or class does not exist.' >&2\nexit 1\n");
        chmod($script, 0700);

        $this->assertFalse($this->fileOutput($script)->print($this->dir . '/batch'));
        $this->assertSame([[
            'Statements not printed: the print command failed',
            ['command' => $script, 'exitCode' => 1, 'stderr' => 'lpr: The printer or class does not exist.'],
        ]], $this->logger->records);
    }

    public function testAMissingProgramIsLoggedNotThrown(): void
    {
        $this->assertFalse($this->fileOutput($this->dir . '/no-such-lpr -P x')->print($this->dir . '/batch'));
        $this->assertCount(1, $this->logger->records);
        $this->assertStringStartsWith('Statements not printed: ', $this->logger->records[0][0]);
    }

    public function testNoPrintCommand(): void
    {
        $this->assertFalse($this->fileOutput('  ')->print($this->dir . '/batch'));
        $this->assertSame(
            [["Statements not printed: no print command is set (OPENEMR_PRINT_COMMAND in the site's config.php)", []]],
            $this->logger->records
        );
    }


    public function testWindowedTextPdfIndentsBodyAndStartsContinuationBelowTopMargin(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            $bag->set('pdf_size', 'LETTER');
            $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
            $block = $env->textAddressBlock('Clinic Name', '100 Main St', 'Fargo, ND 58102', ['Jane Doe', '200 Oak Ave', 'Fargo, ND 58103']);
            $bodyCols = StatementEnvelope::textBodyColumns();
            $bodyIndent = StatementEnvelope::textBodyIndent();
            $pageLines = StatementEnvelope::textBodyPageLines();
            $this->assertSame(5, StatementEnvelope::textBodyMarginColumns());
            $this->assertSame(75, $bodyCols);

            $out = $block['text'];
            $out .= StatementEnvelope::formatTextBodyLine('Clinic Name                    Jane Doe 2026-12-28', $bodyCols, $bodyIndent) . "\n";
            $heading = StatementEnvelope::textChargeHeading('Visit Date', 'Description', 'Amount', $bodyCols);
            $out .= StatementEnvelope::formatTextBodyLine($heading, $bodyCols, $bodyIndent) . "\n\n";
            $count = $block['lines'] + 3;

            $lines = [];
            $rows = [];
            for ($i = 1; $i <= 40; ++$i) {
                $detail = StatementEnvelope::textDetailLine('12/01/2026', 'Office Visit #' . $i, sprintf('%.2f', 100 + $i), $bodyCols) . "\n";
                $lines[] = StatementEnvelope::formatTextBodyBlock($detail, $bodyCols, $bodyIndent);
                $rows[] = 1;
            }
            $footer = StatementEnvelope::formatTextBodyBlock("\nName: Jane Doe  Amount Due: 4820.00\n", $bodyCols, $bodyIndent);
            $batch = StatementEnvelope::windowedDetail(
                $out,
                $count,
                $lines,
                $rows,
                42,
                $pageLines,
                2,
                $footer,
                $heading,
                'Continued',
                $bodyCols,
                $bodyIndent,
                StatementEnvelope::TEXT_BODY_MARGIN_LINES
            );

            $pages = explode("\014", $batch);
            $this->assertGreaterThanOrEqual(2, count($pages));
            $sheet1Lines = explode("\n", $pages[0]);
            foreach (array_slice($sheet1Lines, $block['lines']) as $line) {
                if ($line === '') {
                    continue;
                }
                $this->assertStringStartsWith('     ', $line);
                $this->assertLessThanOrEqual(80, mb_strwidth($line, 'UTF-8'));
            }
            $sheet2Lines = explode("\n", $pages[1]);
            for ($m = 0; $m < StatementEnvelope::TEXT_BODY_MARGIN_LINES; ++$m) {
                $this->assertSame('', $sheet2Lines[$m]);
            }
            $this->assertStringStartsWith($bodyIndent . 'Continued', $sheet2Lines[StatementEnvelope::TEXT_BODY_MARGIN_LINES]);
            foreach ($sheet2Lines as $line) {
                if ($line === '') {
                    continue;
                }
                $this->assertStringStartsWith('     ', $line);
                $this->assertLessThanOrEqual(80, mb_strwidth($line, 'UTF-8'));
            }

            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'drawTextPdf'))->invoke(null, $pages, true);
            $this->assertIsString($pdf);
            $this->assertStringStartsWith('%PDF-', $pdf);
        } finally {
            if (!$had) {
                $bag->remove('pdf_size');
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testStockTextKeepsItsSpacingWhenARowWraps(): void
    {
        $lines = [str_repeat('wrapped words ', 10) . "\n", "next row\n"];
        $stock = new \Cezpdf('LETTER');
        $stock->ezSetMargins(45, 9, 36, 10);
        $stock->selectFont('Courier');
        $stock->ezSetY(747.0); // Letter height less the 45pt top margin.
        foreach ($lines as $line) {
            $stock->ezText($line, 12, ['justification' => 'left', 'leading' => 6]);
        }
        $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'drawTextPdf'))->invoke(null, [implode('', $lines)], false);
        $this->assertIsString($pdf);

        $streams = static fn (string $doc): array => array_values(array_filter(
            explode('endstream', $doc),
            static fn (string $part): bool => str_contains($part, 'FlateDecode')
        ));
        $this->assertNotSame([], $streams($pdf));
        $this->assertSame(
            array_map(static fn (string $part): string => substr($part, (int) strpos($part, 'stream')), $streams($stock->ezOutput())),
            array_map(static fn (string $part): string => substr($part, (int) strpos($part, 'stream')), $streams($pdf))
        );
    }

    public function testWindowedHtmlOverflowPagesHaveTopAndBottomMarginsAcrossBatch(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $css = $env->windowCss();
        $this->assertStringContainsString('@page stmt-a { sheet-size:', $css);
        $this->assertStringContainsString('margin: 0.5in 0 0.5in 0;', $css);
        $this->assertStringContainsString('@page stmt-a :first { sheet-size:', $css);
        $this->assertStringContainsString('margin: 0 0 0.5in 0;', $css);
        $this->assertStringContainsString('@page stmt-b :first { sheet-size:', $css);

        $cfg = $env->mpdfConfig();
        $this->assertSame(0, $cfg['margin_top']);
        $this->assertSame(12.7, $cfg['margin_bottom']);

        $cfg['tempDir'] = sys_get_temp_dir();
        $mpdf = new \Mpdf\Mpdf($cfg);
        $winHtml = $env->windowHtml('Clinic Name', '100 Main St', 'Fargo, ND 58102', ['Jane Doe', '200 Oak Ave', 'Fargo, ND 58103']);
        $rows = '';
        for ($i = 1; $i <= 40; ++$i) {
            $rows .= '<tr><td>2026-12-01</td><td>Office Visit #' . $i . '</td><td align="right">100.00</td></tr>';
        }
        $html = $css
            . '<div class="stmt-env-sheet stmt-env-sheet-a">' . $winHtml . '<div class="stmt-env-body"><table>' . $rows . '</table></div></div>'
            . '<div class="stmt-env-sheet stmt-env-sheet-b">' . $winHtml . '<div class="stmt-env-body"><table>' . $rows . '</table></div></div>';
        $mpdf->WriteHTML($html);
        $this->assertGreaterThanOrEqual(4, $mpdf->page);
    }

    private function fileOutput(string $printCommand): StatementFileOutput
    {
        return new StatementFileOutput('', '', false, false, $printCommand, $this->logger);
    }
}
