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

use Composer\Pcre\Preg;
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


    public function testAStockFallbackPageUsesLetterWhileAWindowedPageKeepsItsPaper(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $batch = StatementEnvelope::markTextPage("Windowed clinic\n", true)
                . "\014"
                . StatementEnvelope::markTextPage("Stock clinic street\n", false)
                . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 419\.530 595\.280\]/', $pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 612\.000 792\.000\]/', $pdf);
            $bag = OEGlobalsBag::getInstance();
            $bag->set('pdf_size', 'EXECUTIVE');
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 521\.860 756\.000\]/', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testAWindowedTextPageKeepsLedgerWhenTheNamedSizeIsUnknownToCezpdf(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'LEDGER');
            $batch = StatementEnvelope::markTextPage("Windowed clinic\n", true) . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertStringContainsString('1224.000 792.000', $pdf);
            $this->assertStringNotContainsString('595.280 841.890', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testAFullWindowedPageOnATightSheetDoesNotOpenABlankPage(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'B4');
            $lines = StatementEnvelope::textPageLines();
            $body = str_repeat("charge line\n", $lines);
            $batch = StatementEnvelope::markTextPage($body, true) . "\014"
                . StatementEnvelope::markTextPage("Stock clinic\n", false) . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            Preg::matchAll('/\/Type\s*\/Page(?!s)/', $pdf, $pages);
            $this->assertCount(2, $pages[0]);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testPrintStripsThePageMarkAndLeavesTheBatchIntact(): void
    {
        $batch = $this->dir . '/batch.txt';
        $marked = StatementEnvelope::markTextPage("Clinic street\n", false) . "\014";
        file_put_contents($batch, $marked);
        $script = $this->dir . '/print.sh';
        file_put_contents($script, "#!/bin/sh\ncp \"\$1\" " . escapeshellarg($this->dir . '/printed') . "\n");
        chmod($script, 0700);
        $output = new StatementFileOutput('', $this->dir, false, false, $script, $this->logger);
        $this->assertTrue($output->print($batch));
        $printed = file_get_contents($this->dir . '/printed');
        $this->assertIsString($printed);
        $this->assertStringNotContainsString("\x1e", $printed);
        $this->assertStringContainsString('Clinic street', $printed);
        $this->assertSame($marked, file_get_contents($batch));
    }

    public function testATextDownloadBodyDropsThePageMark(): void
    {
        $marked = StatementEnvelope::markTextPage("Clinic street\n", false) . "\014";
        $body = (new \ReflectionMethod(StatementFileOutput::class, 'textDownloadBody'))->invoke(null, $marked);
        $this->assertIsString($body);
        $this->assertStringNotContainsString("\x1e", $body);
        $this->assertStringContainsString('Clinic street', $body);
    }

    public function testACleanedCopyIsCreatedOwnerOnly(): void
    {
        $output = new StatementFileOutput('', $this->dir, false, false, '', $this->logger);
        $copy = (new \ReflectionMethod(StatementFileOutput::class, 'writeCleanCopy'))
            ->invoke($output, "cleaned\n", 'stmt-print-');
        $this->assertIsString($copy);
        try {
            $perms = fileperms($copy);
            $this->assertIsInt($perms);
            $this->assertSame(0600, $perms & 0777);
            $this->assertSame("cleaned\n", file_get_contents($copy));
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
    }

    public function testAMixedTextPageKeepsSpaceRuns(): void
    {
        $method = new \ReflectionMethod(StatementFileOutput::class, 'textPageHtml');
        $html = $method->invoke(null, "  City   ST\n", false);
        $this->assertIsString($html);
        $this->assertStringContainsString('&#160;&#160;City&#160;&#160;&#160;ST', $html);
        $this->assertStringContainsString('font-family: ccourier', $html);
        $this->assertStringContainsString('line-height: 12pt', $html);
        $windowed = $method->invoke(null, "  City   ST\n", true);
        $this->assertIsString($windowed);
        $this->assertStringContainsString('line-height: 12pt', $windowed);
        $wide = $method->invoke(null, str_repeat('A', 200) . "\n", true);
        $this->assertIsString($wide);
        $this->assertGreaterThan(1, substr_count($wide, '<br />'));
    }

    public function testAnEmptyTextBatchUsesLetterPaper(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, '');
            $this->assertIsString($pdf);
            $this->assertStringContainsString('612.000 792.000', $pdf);
            $this->assertStringNotContainsString('419.530 595.280', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testAWindowedRa4PageIsNotDrawnOnLetter(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'RA4');
            $batch = StatementEnvelope::markTextPage("Windowed clinic\n", true)
                . "\014"
                . StatementEnvelope::markTextPage("Stock clinic street\n", false)
                . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertStringContainsString('609.450 864.570', $pdf);
            $this->assertStringContainsString('612.000 792.000', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testAWindowedFolioPageKeepsFolioBesideAStockLetterPage(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'FOLIO');
            $batch = StatementEnvelope::markTextPage("Windowed clinic\n", true)
                . "\014"
                . StatementEnvelope::markTextPage("Stock clinic street\n", false)
                . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 612\.000 936\.000\]/', $pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 612\.000 792\.000\]/', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    public function testAWindowedB5PageKeepsB5BesideAStockLetterPage(): void
    {
        $had = array_key_exists('pdf_size', $GLOBALS);
        $previous = $had ? $GLOBALS['pdf_size'] : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'B5');
            $batch = StatementEnvelope::markTextPage("Windowed clinic\n", true)
                . "\014"
                . StatementEnvelope::markTextPage("Stock clinic street\n", false)
                . "\014";
            $pdf = (new \ReflectionMethod(StatementFileOutput::class, 'textPdf'))->invoke(null, $batch);
            $this->assertIsString($pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 498\.900 708\.660\]/', $pdf);
            $this->assertMatchesRegularExpression('/MediaBox \[0 0 612\.000 792\.000\]/', $pdf);
        } finally {
            $bag = OEGlobalsBag::getInstance();
            if (!$had) {
                $bag->remove('pdf_size');
                unset($GLOBALS['pdf_size']);
            } else {
                $bag->set('pdf_size', $previous);
            }
        }
    }

    private function fileOutput(string $printCommand): StatementFileOutput
    {
        return new StatementFileOutput('', '', false, false, $printCommand, $this->logger);
    }
}
