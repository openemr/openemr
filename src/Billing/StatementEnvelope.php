<?php

/**
 * Window geometry for patient statements mailed in a double-window envelope.
 *
 * None keeps the stock layout and the physical remit address. A windowed
 * profile zeroes the margins only when the site template draws the windows,
 * and places the addresses in the first trifold. #9 and #10 use their carton
 * offsets on the PDF paper size. The folded sheet is taken
 * to rest on the bottom of the envelope. mPDF ignores position:absolute, so
 * the windows are table rows. Type is measured in the font the PDF embeds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use Composer\Pcre\Preg;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Pdf\ConfigMpdf;
use OpenEMR\Services\Storage\CacheDirectory;

final readonly class StatementEnvelope
{
    public const PROFILE_DEFAULT = 'default';
    public const PROFILE_HASH9 = 'hash9';
    public const PROFILE_HASH10 = 'hash10';
    public const PROFILE_CUSTOM = 'custom';

    /** Smallest type in a window. 8 pt is the USPS/Canada destination floor. */
    public const MIN_ADDRESS_PT = 8.0;

    /** 2 mm inside the glass (Royal Mail window-internal minimum). */
    public const WINDOW_INSET_IN = 10.0 / 127.0;

    /**
     * Dust from a centimeter rounded to six places. A real miss is larger.
     */
    private const FIT_SLOP_IN = 1.0e-5;

    /** 12 pt Courier descenders extend this far below the baseline. */
    public const TEXT_BODY_MARGIN_COLUMNS = 5;

    public const TEXT_BODY_MARGIN_LINES = 3;

    private const TEXT_DESCENDER_IN = 2.5 / 72.0;

    /** US #9 double-window carton, flap-up height. */
    public const HASH9_ENVELOPE_IN = 3.875;

    /** US #10 double-window carton, flap-up height. */
    public const HASH10_ENVELOPE_IN = 4.125;

    /** mPDF font used in the windows. Same family as the stock PDF body. */
    public const WINDOW_FONT = 'dejavusans';

    /**
     * Remit column in the non-windowed text stub: 7 spaces, 30-char addressee, 1 space.
     */
    public const TEXT_REMIT_COL = 38;

    /**
     * Custom carton numbers: window height x width, from left, from bottom,
     * flap up. Envelope height converts bottoms to letter-top.
     *
     * @param array{
     *   units?: string,
     *   envelope_height?: float|int|string,
     *   return_left?: float|int|string,
     *   return_bottom?: float|int|string,
     *   return_width?: float|int|string,
     *   return_height?: float|int|string,
     *   to_left?: float|int|string,
     *   to_bottom?: float|int|string,
     *   to_width?: float|int|string,
     *   to_height?: float|int|string
     * } $custom
     */
    private ?StatementEnvelopeProfile $profile;

    /**
     * @param array{
     *   units?: string,
     *   envelope_height?: float|int|string,
     *   return_left?: float|int|string,
     *   return_bottom?: float|int|string,
     *   return_width?: float|int|string,
     *   return_height?: float|int|string,
     *   to_left?: float|int|string,
     *   to_bottom?: float|int|string,
     *   to_width?: float|int|string,
     *   to_height?: float|int|string
     * } $custom
     */
    public function __construct(
        string|StatementEnvelopeProfile $profile,
        private array $custom = [],
        private ?string $paper = null,
    ) {
        $this->profile = $profile instanceof StatementEnvelopeProfile
            ? $profile
            : StatementEnvelopeProfile::tryFrom($profile);
    }

    /**
     * Paper passed to the constructor, or null when Globals supplies it.
     */
    private function explicitPaper(): ?string
    {
        if ($this->paper === null || $this->paper === '') {
            return null;
        }

        return $this->paper;
    }

    /**
     * Build from Administration > Billing > Statement envelope globals.
     */
    public static function fromGlobals(): self
    {
        $bag = OEGlobalsBag::getInstance();
        $profile = $bag->getString('statement_envelope');
        if ($profile === '') {
            $profile = self::PROFILE_DEFAULT;
        }
        $units = $bag->getString('statement_env_units');
        if ($units === '') {
            $units = 'in';
        }
        return new self($profile, [
            'units' => $units,
            'envelope_height' => $bag->getString('statement_env_height'),
            'return_left' => $bag->getString('statement_env_return_left'),
            'return_bottom' => $bag->getString('statement_env_return_bottom'),
            'return_width' => $bag->getString('statement_env_return_width'),
            'return_height' => $bag->getString('statement_env_return_height'),
            'to_left' => $bag->getString('statement_env_to_left'),
            'to_bottom' => $bag->getString('statement_env_to_bottom'),
            'to_width' => $bag->getString('statement_env_to_width'),
            'to_height' => $bag->getString('statement_env_to_height'),
        ]);
    }

    /**
     * True when a #9, #10, or valid custom window profile is selected.
     */
    public function isWindowed(): bool
    {
        return $this->geometry() !== null;
    }

    /**
     * A chosen profile whose windows are blank or do not fit the page.
     * None is a valid choice and is not reported here.
     */
    public function isMisconfigured(): bool
    {
        return $this->profile !== StatementEnvelopeProfile::Default && $this->geometry() === null;
    }

    /**
     * The #9 or #10 choice, when that preset is selected.
     */
    public function selectedPreset(): ?StatementEnvelopeProfile
    {
        return match ($this->profile) {
            StatementEnvelopeProfile::Hash9, StatementEnvelopeProfile::Hash10 => $this->profile,
            StatementEnvelopeProfile::Default, StatementEnvelopeProfile::Custom, null => null,
        };
    }

    /**
     * Why a #9 or #10 preset does not fit this paper.
     *
     * Tall means the folded panel is deeper than the envelope.
     * Short means the windows do not fit on that panel.
     */
    public function presetPaperReason(): ?string
    {
        $carton = match ($this->profile) {
            StatementEnvelopeProfile::Hash9 => self::HASH9_ENVELOPE_IN,
            StatementEnvelopeProfile::Hash10 => self::HASH10_ENVELOPE_IN,
            StatementEnvelopeProfile::Default, StatementEnvelopeProfile::Custom, null => null,
        };
        if ($carton === null) {
            return null;
        }
        $paper = $this->explicitPaper();
        $geometry = $this->profile === StatementEnvelopeProfile::Hash9
            ? self::presetHash9($paper)
            : self::presetHash10($paper);
        if ($geometry === null) {
            return null;
        }
        if ($geometry->panel > $carton + 0.0001) {
            return 'tall';
        }
        if (!self::geometryFitsPage($geometry)) {
            return 'short';
        }

        return null;
    }

    /**
     * Billing-facility mailing address, or physical address if mailing is incomplete.
     *
     * @return array{0: string, 1: string}
     */
    public static function facilityRemitAddr(mixed $row): array
    {
        if (!is_array($row)) {
            return ['', ''];
        }
        $str = static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '';
        $mailStreet = $str($row['mail_street'] ?? '');
        $mailStreet2 = $str($row['mail_street2'] ?? '');
        $mailCity = $str($row['mail_city'] ?? '');
        $mailState = $str($row['mail_state'] ?? '');
        $mailZip = $str($row['mail_zip'] ?? '');
        if ($mailStreet !== '' && $mailCity !== '' && $mailState !== '' && $mailZip !== '') {
            $street = $mailStreet;
            if ($mailStreet2 !== '') {
                $street .= "\n" . $mailStreet2;
            }
            return [$street, $mailCity . ', ' . $mailState . ', ' . $mailZip];
        }
        return [
            $str($row['street'] ?? ''),
            $str($row['city'] ?? '') . ', ' . $str($row['state'] ?? '') . ', ' . $str($row['postal_code'] ?? ''),
        ];
    }

    /**
     * Remit street and city line.
     *
     * A window uses a complete mailing address. None keeps the physical address,
     * which is what a site that never sets an envelope already prints.
     *
     * @return array{0: string, 1: string}
     */
    public static function remitLines(mixed $row, bool $windowed): array
    {
        if ($windowed) {
            return self::facilityRemitAddr($row);
        }
        if (!is_array($row)) {
            return ['', ''];
        }
        $str = static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '';
        return [
            $str($row['street'] ?? ''),
            $str($row['city'] ?? '') . ', ' . $str($row['state'] ?? '') . ', ' . $str($row['postal_code'] ?? ''),
        ];
    }

    /**
     * Keep extra remit street lines under the remit column in fixed-width text.
     */
    public static function indentTextRemit(string $remit, int $column = self::TEXT_REMIT_COL): string
    {
        if ($column < 1 || !str_contains($remit, "\n")) {
            return $remit;
        }
        return str_replace("\n", "\n" . str_repeat(' ', $column), $remit);
    }

    /**
     * Scalar statement field as a string, or empty when missing.
     */
    public static function stmtString(mixed $stmt, string $key): string
    {
        if (!is_array($stmt) || !array_key_exists($key, $stmt)) {
            return '';
        }
        $v = $stmt[$key];
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * One addressee line from $stmt['to'], or empty when missing.
     */
    public static function stmtToLine(mixed $stmt, int $index): string
    {
        if (!is_array($stmt) || !isset($stmt['to']) || !is_array($stmt['to'])) {
            return '';
        }
        $v = $stmt['to'][$index] ?? null;
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * Monospace address block for plain-text statements, using envelope geometry.
     *
     * @param list<string> $toLines
     * @return array{text: string, lines: int}
     */
    public function textAddressBlock(string $remitName, string $remitStreet, string $remitCsz, array $toLines): array
    {
        $g = $this->geometry();
        if ($g === null) {
            return ['text' => '', 'lines' => 0];
        }
        $lpi = 6.0;
        $returnPad = self::textWindowPad($g->returnWindow->left);
        $toPad = self::textWindowPad($g->to->left);
        $returnLines = [$remitName];
        foreach (Preg::split("/\n/", $remitStreet) as $ln) {
            $ln = trim($ln);
            if ($ln !== '') {
                $returnLines[] = $ln;
            }
        }
        if (trim($remitCsz) !== '') {
            $returnLines[] = $remitCsz;
        }
        $returnFitted = self::fitTextWindow(
            $returnLines,
            self::textWindowColumns($g->returnWindow),
            self::textRowsInWindow($g->returnWindow->top, $g->returnWindow->h)
        );
        $toColumns = self::textWindowColumns($g->to);
        $toRows = self::textRowsInWindow($g->to->top, $g->to->h);
        $toWrapped = self::wrappedWindowLines($toLines, $toColumns);
        // A partial recipient drops the street and still looks mailable.
        $toFitted = count($toWrapped) <= $toRows ? $toWrapped : [];
        $out = self::padTextToLine('', self::textWindowStartLine($g->returnWindow->top));
        foreach ($returnFitted as $ln) {
            $out .= $returnPad . $ln . "\n";
        }
        $out = self::padTextToLine($out, self::textWindowStartLine($g->to->top));
        foreach ($toFitted as $ln) {
            if ($ln !== '') {
                $out .= $toPad . $ln . "\n";
            }
        }
        $out = self::padTextToLine($out, (int) round($g->panel * $lpi));
        return ['text' => $out, 'lines' => substr_count($out, "\n")];
    }

    public function geometry(): ?StatementEnvelopeGeometry
    {
        // None is the stock text statement. Do not construct mPDF to learn that.
        if ($this->profile === StatementEnvelopeProfile::Default || $this->profile === null) {
            return null;
        }
        if (self::pageSizeInches($this->explicitPaper()) === null) {
            return null;
        }
        $paper = $this->explicitPaper();
        $geometry = match ($this->profile) {
            StatementEnvelopeProfile::Hash9 => self::presetHash9($paper),
            StatementEnvelopeProfile::Hash10 => self::presetHash10($paper),
            StatementEnvelopeProfile::Custom => $this->customGeometry(),
        };
        if ($geometry === null) {
            return null;
        }
        $carton = match ($this->profile) {
            StatementEnvelopeProfile::Hash9 => self::HASH9_ENVELOPE_IN,
            StatementEnvelopeProfile::Hash10 => self::HASH10_ENVELOPE_IN,
            StatementEnvelopeProfile::Custom => null,
        };
        if ($carton !== null && $geometry->panel > $carton + 0.0001) {
            return null;
        }
        if ($this->profile === StatementEnvelopeProfile::Custom) {
            return $geometry;
        }

        return self::geometryFitsPage($geometry) ? $geometry : null;
    }

    /**
     * True when every remit line fits in the return window.
     * A partial return address is not delivered as a windowed text statement.
     */
    public function remitFits(string $name, string $street, string $csz): bool
    {
        $geometry = $this->geometry();
        if ($geometry === null) {
            return false;
        }
        $lines = [];
        $name = trim($name);
        if ($name !== '') {
            $lines[] = $name;
        }
        foreach (Preg::split("/\n/", $street) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $csz = trim($csz);
        if ($csz !== '') {
            $lines[] = $csz;
        }
        if ($lines === []) {
            return false;
        }
        $columns = self::textWindowColumns($geometry->returnWindow);
        $wrapped = self::wrappedWindowLines($lines, $columns);
        $rows = self::textRowsInWindow($geometry->returnWindow->top, $geometry->returnWindow->h);

        return self::linesFitWindow($wrapped, $columns, $rows);
    }

    /**
     * True when every recipient line fits in the recipient window.
     *
     * @param list<string> $toLines
     */
    public function recipientFits(array $toLines): bool
    {
        $geometry = $this->geometry();
        if ($geometry === null) {
            return false;
        }
        $lines = [];
        foreach ($toLines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        if ($lines === []) {
            return false;
        }
        $columns = self::textWindowColumns($geometry->to);
        $wrapped = self::wrappedWindowLines($lines, $columns);
        $rows = self::textRowsInWindow($geometry->to->top, $geometry->to->h);

        return self::linesFitWindow($wrapped, $columns, $rows);
    }

    /**
     * True when the HTML recipient window can show every line.
     *
     * Type may shrink to 8 pt. A line that would be dropped does not fit.
     * This is not the Courier row count used for the plain-text statement.
     *
     * @param list<string> $toLines
     */
    public function htmlRecipientFits(array $toLines): bool
    {
        $geometry = $this->geometry();
        if ($geometry === null) {
            return false;
        }

        return $this->htmlLinesFit($toLines, $geometry->to, 16.0);
    }

    /**
     * True when the HTML return window can show the remit address.
     */
    public function htmlRemitFits(string $name, string $street, string $csz): bool
    {
        $geometry = $this->geometry();
        if ($geometry === null) {
            return false;
        }
        $lines = [];
        $name = trim($name);
        if ($name !== '') {
            $lines[] = $name;
        }
        foreach (Preg::split("/\n/", $street) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $csz = trim($csz);
        if ($csz !== '') {
            $lines[] = $csz;
        }

        return $this->htmlLinesFit($lines, $geometry->returnWindow, 11.0);
    }

    /**
     * True when proportional type at or above 8 pt places every line.
     *
     * @param list<string> $lines
     */
    private function htmlLinesFit(array $lines, StatementWindowBox $box, float $maxPt): bool
    {
        $inset = self::WINDOW_INSET_IN;
        $maxW = $box->w - (2.0 * $inset);
        $maxH = $box->h - (2.0 * $inset);
        if ($maxW <= 0.0 || $maxH <= 0.0) {
            return false;
        }
        $cleaned = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $cleaned[] = $line;
            }
        }
        if ($cleaned === []) {
            return false;
        }
        [$pt, $fitted] = self::fitLines($cleaned, $maxW, $maxH, $maxPt, paper: $this->explicitPaper());
        $wrapped = self::wrapLines($cleaned, $maxW, $pt, $this->explicitPaper());
        if ($wrapped === [] || count($fitted) !== count($wrapped)) {
            return false;
        }
        if ((count($fitted) * ($pt / 72.0)) > ($maxH + 1e-6)) {
            return false;
        }
        foreach ($fitted as $line) {
            if (self::textWidthIn($line, $pt, $this->explicitPaper()) > ($maxW + 1e-6)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Portal copies stay on the stock text layout. A printed or downloaded
     * statement uses the envelope when that profile fits the page.
     */
    public function usesWindowedText(bool $portalDelivery): bool
    {
        return !$portalDelivery && $this->isWindowed();
    }

    /**
     * Which text window cannot hold its lines, or null when both can.
     * Missing geometry is reported as a measurement problem, not here.
     */
    public function textWindowProblem(): ?TextWindowProblem
    {
        $g = $this->geometry();
        if ($g === null) {
            return null;
        }
        $returnOk = self::textWindowColumns($g->returnWindow) >= 1
            && self::textRowsInWindow($g->returnWindow->top, $g->returnWindow->h) >= 1;
        $recipientOk = self::textWindowColumns($g->to) >= 1
            && self::textRowsInWindow($g->to->top, $g->to->h) >= 3;
        if ($returnOk && $recipientOk) {
            return null;
        }
        if (!$returnOk && !$recipientOk) {
            return TextWindowProblem::Both;
        }
        if (!$returnOk) {
            return TextWindowProblem::ReturnWindow;
        }

        return TextWindowProblem::RecipientWindow;
    }

    /**
     * @return array<string, mixed>
     */
    public function mpdfConfig(): array
    {
        $cfg = ConfigMpdf::getConfigMpdf();
        if (!$this->isWindowed()) {
            return $cfg;
        }
        $cfg['margin_left'] = 0;
        $cfg['margin_right'] = 0;
        $cfg['margin_top'] = 0;
        $cfg['margin_bottom'] = 12.7;
        $cfg['margin_header'] = 0;
        $cfg['margin_footer'] = 0;
        $cfg['format'] = $this->explicitPaper() ?? self::sheetFormat();
        $cfg['orientation'] = 'P';
        return $cfg;
    }

    /**
     * HTML for one patient's own PDF. The batch keeps a page break before
     * every sheet after the first, and the window CSS rides on that first
     * sheet. A later patient's file is a new document, so it needs the CSS
     * and must not open on a blank page.
     */
    public function individualDocument(string $html): string
    {
        if (!str_contains($html, 'stmt-env-sheet')) {
            return $html;
        }
        $html = str_replace(' style="page-break-before:always;"', '', $html);
        $css = $this->windowCss();
        if ($css !== '' && !str_contains($html, $css)) {
            $html = $css . $html;
        }

        return $html;
    }

    /**
     * Page CSS for windowed mPDF (zero margins, first-page table layout).
     */
    public function windowCss(): string
    {
        if (!$this->isWindowed()) {
            return '';
        }
        $sheet = $this->explicitPaper() ?? self::sheetFormat();
        return '<style>
@page { sheet-size: ' . $sheet . '; margin: 0.5in 0 0.5in 0; }
@page stmt-a { sheet-size: ' . $sheet . '; margin: 0.5in 0 0.5in 0; }
@page stmt-a :first { sheet-size: ' . $sheet . '; margin: 0 0 0.5in 0; }
@page stmt-b { sheet-size: ' . $sheet . '; margin: 0.5in 0 0.5in 0; }
@page stmt-b :first { sheet-size: ' . $sheet . '; margin: 0 0 0.5in 0; }
body { margin: 0; padding: 0; }
.stmt-env-sheet { margin: 0; padding: 0; }
.stmt-env-sheet-a { page: stmt-a; }
.stmt-env-sheet-b { page: stmt-b; }
.stmt-env-windows td { font-family: ' . self::WINDOW_FONT . '; }
.stmt-env-body { margin: 0; padding: 0.15in 0.40in 0.08in 0.40in; }
.stmt-env-stub { margin: 0; padding: 0.08in 0.40in 0.10in 0.40in; }
.stmt-env-sheet + .stmt-env-sheet { page-break-before: always; }
</style>';
    }

    /**
     * @param list<string>|mixed $toLines
     */
    public function windowHtml(string $returnName, string $returnStreet, string $returnCsz, mixed $toLines): string
    {
        $g = $this->geometry();
        if ($g === null) {
            return '';
        }
        $returnLines = [$returnName];
        foreach (Preg::split("/\n/", $returnStreet) as $ln) {
            $ln = trim((string) $ln);
            if ($ln !== '') {
                $returnLines[] = $ln;
            }
        }
        if (trim($returnCsz) !== '') {
            $returnLines[] = $returnCsz;
        }
        $to = [];
        if (is_array($toLines)) {
            foreach ($toLines as $line) {
                if (!is_scalar($line)) {
                    continue;
                }
                $line = trim((string) $line);
                if ($line !== '') {
                    $to[] = $line;
                }
            }
        }

        $returnBox = $g->returnWindow;
        $toBox = $g->to;
        $h = static fn(float $n): string => sprintf('%.4fin', $n);
        $pt = static fn(float $in): string => sprintf('%.2f', $in * 72);

        $top = max(0.0, $returnBox->top);
        $gap = max(0.0, $toBox->top - ($returnBox->top + $returnBox->h));
        $rest = max(0.0, $g->panel - ($toBox->top + $toBox->h));

        $pagePt = sprintf('%.2f', $g->pageW * 72);
        return '<table class="stmt-env-windows" cellpadding="0" cellspacing="0" style="width:' . $pagePt . 'pt;height:' . $h($g->panel) . ';border:0;">'
            . '<tr><td height="' . $pt($top) . '" style="height:' . $h($top) . ';font-size:1px;line-height:' . $h($top) . ';">&nbsp;</td></tr>'
            . '<tr>' . $this->addrCell($returnLines, $returnBox, 11.0, $g->pageW) . '</tr>'
            . '<tr><td height="' . $pt($gap) . '" style="height:' . $h($gap) . ';font-size:1px;line-height:' . $h($gap) . ';">&nbsp;</td></tr>'
            . '<tr>' . $this->addrCell($to, $toBox, 16.0, $g->pageW) . '</tr>'
            . '<tr><td height="' . $pt($rest) . '" style="height:' . $h($rest) . ';font-size:1px;line-height:' . $h($rest) . ';">&nbsp;</td></tr>'
            . '</table>';
    }

    /**
     * Wrap and shrink to fit. Type will not go below MIN_ADDRESS_PT.
     *
     * @param list<string> $lines
     * @return array{0: float, 1: list<string>}
     */
    public static function fitLines(
        array $lines,
        float $maxW,
        float $maxH,
        float $maxPt,
        float $minPt = self::MIN_ADDRESS_PT,
        float $lineHeight = 1.00,
        ?string $paper = null,
    ): array {
        for ($pt = $maxPt; $pt >= $minPt - 0.0001; $pt -= 0.05) {
            $wrapped = self::wrapLines($lines, $maxW, $pt, $paper);
            if ($wrapped === []) {
                return [$pt, $wrapped];
            }
            $widest = 0.0;
            foreach ($wrapped as $ln) {
                $widest = max($widest, self::textWidthIn($ln, $pt, $paper));
            }
            $h = count($wrapped) * ($pt / 72.0) * $lineHeight;
            if ($widest <= $maxW && $h <= $maxH) {
                return [$pt, $wrapped];
            }
        }
        // Floor size: keep whole lines that fit $maxH. Extra lines are dropped.
        return [$minPt, self::clipLines(self::wrapLines($lines, $maxW, $minPt, $paper), $maxH, $minPt, $lineHeight)];
    }

    /**
     * US #9: return 1-3/16 x 3-1/2, 3/8 left, 2 from bottom; patient 1 x 4, 3/8 left, 1/2 from bottom.
     */
    public static function presetHash9(?string $paper = null): ?StatementEnvelopeGeometry
    {
        $size = self::pageSizeInches($paper);
        if ($size === null) {
            return null;
        }
        [$pageW, $pageH] = $size;
        return self::fromBottomOrigin(
            left: 0.375,
            returnH: 1.1875,
            returnW: 3.500,
            returnFromBottom: 2.000,
            toH: 1.000,
            toW: 4.000,
            toFromBottom: 0.500,
            pageW: $pageW,
            pageH: $pageH
        );
    }

    /**
     * US #10: return 1 x 3-1/2, 1/2 left, 2-1/2 from bottom; patient 1-3/8 x 4, 1/2 left, 3/4 from bottom.
     */
    public static function presetHash10(?string $paper = null): ?StatementEnvelopeGeometry
    {
        $size = self::pageSizeInches($paper);
        if ($size === null) {
            return null;
        }
        [$pageW, $pageH] = $size;
        return self::fromBottomOrigin(
            left: 0.5,
            returnH: 1.0,
            returnW: 3.5,
            returnFromBottom: 2.5,
            toH: 1.375,
            toW: 4.0,
            toFromBottom: 0.75,
            pageW: $pageW,
            pageH: $pageH
        );
    }

    /**
     * Convert carton from-bottom numbers to the top of the folded panel.
     * The panel rests on the bottom of the envelope, so a taller envelope
     * leaves the spare under the flap instead of shifting the windows up.
     */
    private static function fromBottomOrigin(
        float $left,
        float $returnH,
        float $returnW,
        float $returnFromBottom,
        float $toH,
        float $toW,
        float $toFromBottom,
        float $pageW = 8.5,
        float $pageH = 11.0
    ): StatementEnvelopeGeometry {
        $panel = $pageH / 3.0;

        return new StatementEnvelopeGeometry(
            pageW: $pageW,
            pageH: $pageH,
            panel: $panel,
            left: $left,
            returnWindow: new StatementWindowBox(
                top: $panel - ($returnFromBottom + $returnH),
                h: $returnH,
                w: $returnW,
                left: $left,
            ),
            to: new StatementWindowBox(
                top: $panel - ($toFromBottom + $toH),
                h: $toH,
                w: $toW,
                left: $left,
            ),
        );
    }

    private function customGeometry(): ?StatementEnvelopeGeometry
    {
        $unit = self::normalizeUnit($this->custom['units'] ?? 'in');
        $envH = self::parseLength($this->custom['envelope_height'] ?? null, $unit);
        $returnLeft = self::parseLength($this->custom['return_left'] ?? null, $unit);
        $returnBottom = self::parseLength($this->custom['return_bottom'] ?? null, $unit);
        $returnW = self::parseLength($this->custom['return_width'] ?? null, $unit);
        $returnH = self::parseLength($this->custom['return_height'] ?? null, $unit);
        $toLeft = self::parseLength($this->custom['to_left'] ?? null, $unit);
        $toBottom = self::parseLength($this->custom['to_bottom'] ?? null, $unit);
        $toW = self::parseLength($this->custom['to_width'] ?? null, $unit);
        $toH = self::parseLength($this->custom['to_height'] ?? null, $unit);
        if (
            $envH === null || $returnLeft === null || $returnBottom === null
            || $returnW === null || $returnH === null
            || $toLeft === null || $toBottom === null || $toW === null || $toH === null
            || !is_finite($envH) || !is_finite($returnLeft) || !is_finite($returnBottom)
            || !is_finite($returnW) || !is_finite($returnH)
            || !is_finite($toLeft) || !is_finite($toBottom) || !is_finite($toW) || !is_finite($toH)
            || $envH <= 0.0 || $returnW <= 0.0 || $returnH <= 0.0 || $toW <= 0.0 || $toH <= 0.0
            || $returnLeft < -self::FIT_SLOP_IN || $toLeft < -self::FIT_SLOP_IN
            || $returnBottom < -self::FIT_SLOP_IN || $toBottom < -self::FIT_SLOP_IN
            || ($returnBottom + $returnH) > ($envH + self::FIT_SLOP_IN)
            || ($toBottom + $toH) > ($envH + self::FIT_SLOP_IN)
        ) {
            return null;
        }
        $size = self::pageSizeInches($this->explicitPaper());
        if ($size === null) {
            return null;
        }
        [$pageW, $pageH] = $size;
        $g = self::fromBottomOrigin(
            left: $returnLeft,
            returnH: $returnH,
            returnW: $returnW,
            returnFromBottom: $returnBottom,
            toH: $toH,
            toW: $toW,
            toFromBottom: $toBottom,
            pageW: $pageW,
            pageH: $pageH
        );
        $g = new StatementEnvelopeGeometry(
            $g->pageW,
            $g->pageH,
            $g->panel,
            $returnLeft,
            $g->returnWindow,
            $g->to->withLeft($toLeft),
        );
        if ($g->panel > $envH + 0.0001) {
            return null;
        }
        if (!self::geometryFitsPage($g)) {
            return null;
        }
        return $g;
    }

    private static function geometryFitsPage(StatementEnvelopeGeometry $g): bool
    {
        $ret = $g->returnWindow;
        $to = $g->to;
        $top = $ret->top;
        $gap = $to->top - ($ret->top + $ret->h);
        $rest = $g->panel - ($to->top + $to->h);
        if ($top < -self::FIT_SLOP_IN || $gap < -self::FIT_SLOP_IN || $rest < -self::FIT_SLOP_IN) {
            return false;
        }
        if ($ret->left + $ret->w > $g->pageW + self::FIT_SLOP_IN || $to->left + $to->w > $g->pageW + self::FIT_SLOP_IN) {
            return false;
        }
        if ($ret->top + $ret->h > $g->panel + self::FIT_SLOP_IN || $to->top + $to->h > $g->panel + self::FIT_SLOP_IN) {
            return false;
        }
        $minGlyph = self::MIN_ADDRESS_PT / 72.0;
        $minH = $minGlyph + (2.0 * self::WINDOW_INSET_IN);
        $minW = $minGlyph + (2.0 * self::WINDOW_INSET_IN);
        if ($ret->h < $minH || $to->h < $minH || $ret->w < $minW || $to->w < $minW) {
            return false;
        }
        return true;
    }

    /**
     * 1 in = 2.54 cm exactly (127/50).
     */
    public static function centimetersToInches(float $cm): float
    {
        return round($cm * 50.0 / 127.0, 6);
    }

    /**
     * 'cm' or 'in'. Anything else is inches.
     */
    public static function normalizeUnit(mixed $unit): string
    {
        if (!is_string($unit) && !is_int($unit) && !is_float($unit)) {
            return 'in';
        }
        $u = strtolower(trim((string) $unit));
        return $u === 'cm' ? 'cm' : 'in';
    }

    /**
     * Unit named in the text, if any.
     */
    public static function unitFromText(string $text): ?string
    {
        $s = strtolower(trim($text));
        if (str_ends_with($s, '"')) {
            return 'in';
        }
        if (Preg::match('/(?:centimeters|centimetres|centimeter|centimetre|cm)\.?$/', $s) === 1) {
            return 'cm';
        }
        if (Preg::match('/(?:inches|inch|in)\.?$/', $s) === 1) {
            return 'in';
        }
        return null;
    }

    /**
     * Keep $text inside $columns display columns without splitting a character.
     */
    /**
     * Rows the text PDF paints for one source line.
     *
     * A line that ends with an amount wraps on spaces. Any other line
     * that is wider than the sheet is clipped, so it stays one row.
     */
    public static function textRows(string $line, int $columns): int
    {
        if ($columns < 1 || self::displayColumns($line) <= $columns) {
            return 1;
        }
        if (Preg::match('/\d+\.\d{2}$/', $line) !== 1) {
            return 1;
        }

        return self::wrappedAmountRows($line, $columns);
    }

    /**
     * Courier columns in $text. A combining mark still takes a column.
     */
    private static function displayColumns(string $text): int
    {
        $width = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $w = mb_strwidth($ch, 'UTF-8');
            $width += $w < 1 ? 1 : $w;
        }

        return $width;
    }

    /**
     * Rows an amount line paints when the writer breaks on a space.
     *
     * A word that cannot share the current row starts the next one.
     * A word wider than the sheet takes more than one row.
     */
    private static function wrappedAmountRows(string $line, int $columns): int
    {
        $words = Preg::split('/\s+/u', trim($line));
        $rows = 1;
        $used = 0;
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            $width = self::displayColumns($word);
            if ($width > $columns) {
                if ($used > 0) {
                    $rows++;
                    $used = 0;
                }
                $rows += intdiv($width - 1, $columns);
                $used = $width % $columns;
                if ($used === 0) {
                    $used = $columns;
                }
                continue;
            }
            $need = $used === 0 ? $width : $used + 1 + $width;
            if ($need > $columns) {
                $rows++;
                $used = $width;
                continue;
            }
            $used = $need;
        }

        return $rows;
    }

    public static function fitColumns(string $text, int $columns): string
    {
        if ($columns < 1) {
            return '';
        }
        $out = '';
        $width = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $w = mb_strwidth($ch, 'UTF-8');
            if ($w < 1) {
                $w = 1;
            }
            if ($width + $w > $columns) {
                break;
            }
            $out .= $ch;
            $width += $w;
        }
        if ($width < $columns) {
            $out .= str_repeat(' ', $columns - $width);
        }

        return $out;
    }

    /**
     * Length to inches. Text may name in or cm; otherwise $unit is used.
     */
    public static function parseLength(mixed $value, string $unit = 'in'): ?float
    {
        if (is_string($value) && self::conflictingUnits($value)) {
            return null;
        }
        $unit = is_string($value) ? self::unitFromText($value) ?? self::normalizeUnit($unit) : self::normalizeUnit($unit);
        return self::toInches(self::parseInch($value), $unit);
    }

    /**
     * A quote and a centimeter suffix, or both unit words, are not one unit.
     */
    private static function conflictingUnits(string $text): bool
    {
        $s = strtolower(trim($text));
        $hasCentimeter = Preg::match(
            '/(?:centimeters|centimetres|centimeter|centimetre|(?<![a-z])cm)/',
            $s
        ) === 1;
        $hasInch = str_contains($s, '"')
            || Preg::match('/(?:inches|inch|(?<![a-z])in(?![a-z]))/', $s) === 1;

        return $hasCentimeter && $hasInch;
    }

    /**
     * Convert a parsed carton number to inches.
     */
    public static function toInches(?float $n, string $unit): ?float
    {
        if ($n === null) {
            return null;
        }
        if (self::normalizeUnit($unit) === 'cm') {
            return self::centimetersToInches($n);
        }
        return $n;
    }

    /**
     * Number from a carton or a ruler: 3/8, 1-3/16, 3 7/8, 0.375, or 9.8425.
     */
    public static function parseInch(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        if (self::conflictingUnits($value)) {
            return null;
        }
        $s = strtolower(trim($value));
        $s = Preg::replace(
            '/(?:centimeters|centimetres|centimeter|centimetre|inches|inch|cm|in)\.?$/',
            '',
            $s
        );
        if (str_ends_with($s, '"')) {
            $s = substr($s, 0, -1);
        }
        $s = trim(Preg::replace('/\s+/', ' ', $s));
        if ($s === '') {
            return null;
        }
        if (
            Preg::match('/^(\d+)\s*-\s*(\d+)\s*\/\s*(\d+)$/', $s, $m) === 1
            && isset($m[1], $m[2], $m[3])
        ) {
            $den = (float) $m[3];
            return $den === 0.0 ? null : (float) $m[1] + ((float) $m[2] / $den);
        }
        if (
            Preg::match('/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/', $s, $m) === 1
            && isset($m[1], $m[2], $m[3])
        ) {
            $den = (float) $m[3];
            return $den === 0.0 ? null : (float) $m[1] + ((float) $m[2] / $den);
        }
        if (
            Preg::match('/^(\d+)\s*\/\s*(\d+)$/', $s, $m) === 1
            && isset($m[1], $m[2])
        ) {
            $den = (float) $m[2];
            return $den === 0.0 ? null : (float) $m[1] / $den;
        }
        if (is_numeric($s)) {
            return (float) $s;
        }
        return null;
    }

    /**
     * @param list<string> $lines
     */
    private function addrCell(array $lines, StatementWindowBox $box, float $maxPt, float $pageW): string
    {
        $inset = self::WINDOW_INSET_IN;
        $maxW = $box->w - 2 * $inset;
        $maxH = $box->h - 2 * $inset;
        [$pt, $fitted] = self::fitLines($lines, $maxW, $maxH, $maxPt, paper: $this->explicitPaper());
        $lh = 1.00;
        $html = [];
        foreach ($fitted as $ln) {
            $html[] = self::esc($ln);
        }
        $inner = implode('<br />', $html);
        $padL = $box->left + $inset;
        $padR = $pageW - $box->left - $box->w + $inset;
        $h = static fn(float $n): string => sprintf('%.4fin', $n);

        return '<td height="' . sprintf('%.2f', $box->h * 72) . '" align="left" valign="top" style="'
            . 'height:' . $h($box->h) . ';'
            . 'padding-left:' . $h($padL) . ';'
            . 'padding-right:' . $h($padR) . ';'
            . 'padding-top:' . $h($inset) . ';'
            . 'padding-bottom:0;'
            . 'text-align:left;vertical-align:top;'
            . 'font-family:' . self::WINDOW_FONT . ';font-size:' . sprintf('%.2fpt', $pt) . ';'
            . 'line-height:' . $lh . ';">'
            . $inner
            . '</td>';
    }

    /**
     * HTML-escape one address line for mPDF.
     */
    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function wrapLines(array $lines, float $maxWidthIn, float $pt, ?string $paper = null): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (self::textWidthIn($line, $pt, $paper) <= $maxWidthIn) {
                $out[] = $line;
                continue;
            }
            $words = Preg::split('/\s+/', $line) ?: [$line];
            $cur = '';
            foreach ($words as $word) {
                if (self::textWidthIn($word, $pt, $paper) > $maxWidthIn) {
                    if ($cur !== '') {
                        $out[] = $cur;
                        $cur = '';
                    }
                    foreach (self::splitToken($word, $maxWidthIn, $pt, $paper) as $piece) {
                        $out[] = $piece;
                    }
                    continue;
                }
                $try = ($cur === '') ? $word : ($cur . ' ' . $word);
                if (self::textWidthIn($try, $pt, $paper) <= $maxWidthIn) {
                    $cur = $try;
                } else {
                    if ($cur !== '') {
                        $out[] = $cur;
                    }
                    $cur = $word;
                }
            }
            if ($cur !== '') {
                $out[] = $cur;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private static function splitToken(string $word, float $maxWidthIn, float $pt, ?string $paper = null): array
    {
        $out = [];
        $cur = '';
        foreach (mb_str_split($word, 1, 'UTF-8') as $ch) {
            $try = $cur . $ch;
            if ($cur !== '' && self::textWidthIn($try, $pt, $paper) > $maxWidthIn) {
                $out[] = $cur;
                $cur = $ch;
            } else {
                $cur = $try;
            }
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out !== [] ? $out : [$word];
    }

    /**
     * First column at or after the left inset, at 10 characters per inch.
     */
    private static function textWindowStartColumn(float $left): int
    {
        return (int) ceil((($left + self::WINDOW_INSET_IN) * 10.0) - 1e-9);
    }

    private static function textWindowPad(float $left): string
    {
        return str_repeat(' ', max(0, self::textWindowStartColumn($left)));
    }

    /**
     * Character capacity between the aligned start and the right inset.
     */
    private static function textWindowColumns(StatementWindowBox $box): int
    {
        $start = self::textWindowStartColumn($box->left);
        $end = (int) floor((($box->left + $box->w - self::WINDOW_INSET_IN) * 10.0) + 1e-9);

        return max(0, $end - $start);
    }

    /**
     * First source line at or after the top inset, at 6 lines per inch.
     */
    private static function textWindowStartLine(float $top): int
    {
        return (int) ceil((($top + self::WINDOW_INSET_IN) * 6.0) - 1e-9);
    }

    /**
     * Rows whose Cezpdf baseline stays inside the glass.
     *
     * The text PDF advances one line before it draws, so source line i
     * is painted at (i + 1) / 6 inches. The baseline has to clear the
     * glass by a Courier descender, so a row that ends on the edge is
     * not usable.
     */
    private static function textRowsInWindow(float $top, float $height): int
    {
        $start = self::textWindowStartLine($top);
        $bottom = $top + $height - self::WINDOW_INSET_IN;
        $last = (int) floor(($bottom * 6.0) + 1e-9) - 1;
        if ($last < $start) {
            return 0;
        }

        return $last - $start + 1;
    }

    /**
     * Wrap and clip monospace lines to the aligned window. Prefer the last line.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function fitTextWindow(array $lines, int $maxChars, int $maxLines): array
    {
        if ($maxChars < 1 || $maxLines < 1) {
            return [];
        }

        return self::keepLastLines(self::wrappedWindowLines($lines, $maxChars), $maxLines);
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function wrappedWindowLines(array $lines, int $maxChars): array
    {
        if ($maxChars < 1) {
            return [];
        }
        $wrapped = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            foreach (self::wrapMonospace($line, $maxChars) as $piece) {
                $wrapped[] = $piece;
            }
        }

        return $wrapped;
    }

    /**
     * A character wider than the window is still one piece. It does not fit.
     *
     * @param list<string> $wrapped
     */
    private static function linesFitWindow(array $wrapped, int $columns, int $rows): bool
    {
        if ($wrapped === [] || $columns < 1 || count($wrapped) > $rows) {
            return false;
        }
        foreach ($wrapped as $line) {
            if (self::displayColumns($line) > $columns) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function wrapMonospace(string $line, int $maxChars): array
    {
        $words = Preg::split('/\s+/u', $line) ?: [$line];
        $out = [];
        $cur = '';
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            if (self::displayColumns($word) > $maxChars) {
                if ($cur !== '') {
                    $out[] = $cur;
                    $cur = '';
                }
                $chars = mb_str_split($word, 1, 'UTF-8');
                $piece = '';
                foreach ($chars as $ch) {
                    if ($piece !== '' && self::displayColumns($piece . $ch) > $maxChars) {
                        $out[] = $piece;
                        $piece = $ch;
                    } else {
                        $piece .= $ch;
                    }
                }
                $out[] = $piece;
                continue;
            }
            $try = ($cur === '') ? $word : ($cur . ' ' . $word);
            if (self::displayColumns($try) <= $maxChars) {
                $cur = $try;
            } else {
                if ($cur !== '') {
                    $out[] = $cur;
                }
                $cur = $word;
            }
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function keepLastLines(array $lines, int $maxLines): array
    {
        if ($maxLines < 1) {
            return [];
        }
        if (count($lines) <= $maxLines) {
            return $lines;
        }
        $last = $lines[array_key_last($lines)];
        if ($maxLines === 1) {
            return [$last];
        }
        $head = array_slice($lines, 0, $maxLines - 1);
        $head[] = $last;
        return $head;
    }

    /**
     * Pad $out with newlines so the next content starts at 0-based $line.
     */
    private static function padTextToLine(string $out, int $line): string
    {
        return $out . str_repeat("\n", max(0, $line - substr_count($out, "\n")));
    }

    /**
     * Keep whole wrapped lines that fit $maxH at $pt. Prefer the last line.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function clipLines(
        array $lines,
        float $maxH,
        float $pt,
        float $lineHeight
    ): array {
        if ($lines === []) {
            return $lines;
        }
        $lineIn = ($pt / 72.0) * $lineHeight;
        if ($lineIn <= 0.0) {
            return $lines;
        }
        $maxLines = (int) floor(($maxH / $lineIn) + 1e-9);
        return self::keepLastLines($lines, $maxLines);
    }

    /**
     * String width in inches at $pt, from the font the window actually embeds.
     */
    private static function textWidthIn(string $s, float $pt, ?string $paper = null): float
    {
        if ($s === '') {
            return 0.0;
        }
        $pdf = self::measurePdf($paper ?? self::sheetFormat());
        if ($pdf === null) {
            return 0.0;
        }
        $pdf->SetFont(self::WINDOW_FONT, '', $pt);
        // mPDF reports the current user unit, which is millimetres.
        $widthMm = $pdf->GetStringWidth($s);
        if (!is_int($widthMm) && !is_float($widthMm)) {
            return 0.0;
        }
        return $widthMm / 25.4;
    }

    /**
     * Paper name safe to put in CSS. Falls back to letter when unset.
     */
    /**
     * Source lines that fit one sheet of the selected paper.
     *
     * Windowed text is Courier at 6 lines per inch. A shorter sheet, such as
     * A5, holds fewer lines than the letter layout the stub was written for.
     */
    public static function textPageLines(): int
    {
        $size = self::pageSizeInches();
        if ($size === null) {
            return 1;
        }
        // Cezpdf advances one line before it draws, so height*6 puts the
        // last baseline on the edge of the sheet. Leave a Courier descender
        // under that baseline. A sheet whose last baseline already clears
        // the edge keeps its exact count.
        $raw = (int) floor(($size[1] * 6.0) + 1e-6);
        $cleared = (int) floor((($size[1] - self::TEXT_DESCENDER_IN) * 6.0) + 1e-9);

        return max(1, min($raw, $cleared));
    }

    /**
     * Courier columns on one sheet. Twelve-point Courier is ten characters an inch.
     */
    /**
     * The media box Cezpdf should draw, in points.
     *
     * Cezpdf paints A4 when it does not know the paper name. The line
     * budget already used this measured size, so the page has to match it.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function textPaperBox(): ?array
    {
        $size = self::pageSizeInches();
        if ($size === null) {
            return null;
        }

        return [0.0, 0.0, $size[0] * 72.0, $size[1] * 72.0];
    }

    public static function textPageColumns(): int
    {
        $size = self::pageSizeInches();
        if ($size === null) {
            return 1;
        }

        return max(1, (int) floor(($size[0] * 10.0) + 1e-6));
    }

    /**
     * Left and right body margin in Courier columns (0.5 in on Letter).
     */
    public static function textBodyMarginColumns(): int
    {
        return min(self::TEXT_BODY_MARGIN_COLUMNS, max(0, (int) floor((self::textPageColumns() - 25) / 2)));
    }

    /**
     * Leading spaces applied to every body line below the address windows.
     */
    public static function textBodyIndent(): string
    {
        return str_repeat(' ', self::textBodyMarginColumns());
    }

    /**
     * Usable Courier columns for windowed body lines between left and right margins.
     */
    public static function textBodyColumns(): int
    {
        return max(1, self::textPageColumns() - (2 * self::textBodyMarginColumns()));
    }

    /**
     * Usable Courier lines on a windowed sheet, leaving a bottom printer margin.
     */
    public static function textBodyPageLines(): int
    {
        return max(1, self::textPageLines() - self::TEXT_BODY_MARGIN_LINES);
    }

    /**
     * Wrap one body line to $bodyColumns and prefix each non-empty wrapped row with $indent.
     */
    public static function formatTextBodyLine(string $line, int $bodyColumns, string $indent): string
    {
        if ($line === '') {
            return '';
        }
        $wrapped = self::plainTextLines($line, $bodyColumns);
        $out = [];
        foreach ($wrapped as $row) {
            $out[] = $row === '' ? '' : $indent . $row;
        }

        return implode("\n", $out);
    }

    /**
     * Wrap and indent every line of a multi-line body block, preserving any trailing newline.
     */
    public static function formatTextBodyBlock(string $text, int $bodyColumns, string $indent): string
    {
        $endsWithNewline = str_ends_with($text, "\n");
        $body = $endsWithNewline ? substr($text, 0, -1) : $text;
        $lines = explode("\n", $body);
        $out = [];
        foreach ($lines as $line) {
            $out[] = self::formatTextBodyLine($line, $bodyColumns, $indent);
        }

        return implode("\n", $out) . ($endsWithNewline ? "\n" : '');
    }

    /**
     * Column heading for one windowed plain-text charge row.
     *
     * The visit, description, and amount use the same widths as a detail
     * row, so the heading stays on the sheet with the charges under it.
     */
    public static function textChargeHeading(
        string $visit,
        string $description,
        string $amount,
        int $pageColumns
    ): string {
        $visitField = sprintf('%-10s  ', $visit);
        $amountField = sprintf('%8s', $amount);
        $width = max(1, $pageColumns - self::displayColumns($visitField) - self::displayColumns($amountField));

        return $visitField . self::fitColumns($description, $width) . $amountField;
    }

    /**
     * Column heading for one windowed HTML charge row.
     *
     * The visit field is ten columns and two spaces, the same widths as
     * the detail rows under it. The stock heading is left alone.
     */
    public static function htmlChargeHeading(string $visit, string $description, string $amount): string
    {
        return sprintf('%-10s  %-45s%8s', $visit, $description, $amount);
    }

    /**
     * Rows already used before the first charge on a windowed text sheet.
     *
     * The address block is counted by the caller. Five clinic lines and
     * thirteen payment-stub lines follow. The city line is one of those
     * five, and a wrap of that line is reserved here.
     */
    public static function textHeaderRows(int $addressLines, string $cityAmountLine): int
    {
        return $addressLines + 17 + count(self::plainTextLines($cityAmountLine, self::textBodyColumns()));
    }

    /**
     * One windowed detail row that stays inside $columns.
     *
     * The date keeps ten columns and two spaces. The amount keeps the
     * last columns of the first line. A description that is wider wraps
     * onto following lines instead of being cut off.
     */
    public static function textDetailLine(string $date, string $description, string $amount, int $columns): string
    {
        $dateField = sprintf('%-10s  ', $date);
        $amountField = sprintf('%8s', $amount);
        $descWidth = $columns - self::displayColumns($dateField) - self::displayColumns($amountField);
        if ($descWidth < 1) {
            $descWidth = 1;
        }
        $parts = self::wrapMonospace($description, $descWidth);
        if ($parts === []) {
            $parts = [''];
        }
        $blankDate = str_repeat(' ', self::displayColumns($dateField));
        $blankAmount = str_repeat(' ', self::displayColumns($amountField));
        $lines = [];
        foreach ($parts as $index => $part) {
            $lines[] = ($index === 0 ? $dateField : $blankDate)
                . self::fitColumns($part, $descWidth)
                . ($index === 0 ? $amountField : $blankAmount);
        }

        return implode("\n", $lines);
    }

    /**
     * How many detail lines from $start fit in $room painted rows.
     * A line is never split. Zero means the next line does not fit.
     *
     * @param list<int> $lineRows
     */
    public static function textLinesWithin(int $room, array $lineRows, int $start): int
    {
        $total = count($lineRows);
        if ($room < 1 || $start < 0 || $start >= $total) {
            return 0;
        }
        $used = 0;
        $show = 0;
        for ($index = $start; $index < $total; ++$index) {
            $rows = max(1, $lineRows[$index]);
            if ($used + $rows > $room) {
                break;
            }
            $used += $rows;
            ++$show;
        }

        return $show;
    }

    /**
     * Windowed plain text. A short statement keeps the footer on the first sheet.
     * The remaining charges continue on the next sheet, and the footer follows
     * the last charge.
     *
     * @param list<string> $lines
     * @param list<int> $rowCounts
     */
    public static function windowedDetail(
        string $out,
        int $count,
        array $lines,
        array $rowCounts,
        int $padTo,
        int $pageLines,
        int $footerRows,
        string $footer,
        string $heading,
        string $continued,
        int $columns,
        string $indent = '',
        int $topMarginLines = 0
    ): string {
        $total = count($lines);
        $reserved = $pageLines > 0 ? StatementEnvelope::textDetailRoom($padTo, $count) : $total;
        if (StatementEnvelope::textLinesWithin($reserved, $rowCounts, 0) >= $total) {
            for ($shown = 0; $shown < $total; ++$shown) {
                $out .= $lines[$shown];
                $count += $rowCounts[$shown];
            }
            if (StatementEnvelope::textFooterContinues($count, $footerRows, $pageLines)) {
                $out .= "\014" . ($topMarginLines > 0 ? str_repeat("\n", $topMarginLines) : '');
            } else {
                while ($count < $padTo) {
                    $out .= "\n";
                    ++$count;
                }
            }

            return $out . $footer;
        }

        $index = 0;
        $guard = 0;
        while ($index < $total && $guard < $total + 2) {
            ++$guard;
            if ($index > 0) {
                $out .= "\014" . ($topMarginLines > 0 ? str_repeat("\n", $topMarginLines) : '');
                $bannerRaw = $continued . "\n\n" . $heading . "\n\n";
                $out .= $indent !== ''
                    ? self::formatTextBodyBlock($bannerRaw, $columns, $indent)
                    : $bannerRaw;
                $pieces = explode("\n", $bannerRaw);
                if ($pieces[array_key_last($pieces)] === '') {
                    array_pop($pieces);
                }
                $count = $topMarginLines;
                foreach ($pieces as $piece) {
                    $count += $piece === '' ? 1 : count(StatementEnvelope::plainTextLines($piece, $columns));
                }
            }
            $room = $pageLines > $count ? $pageLines - $count : 0;
            if ($index > 0) {
                $withFooter = $room > $footerRows ? $room - $footerRows : 0;
                if ($index + StatementEnvelope::textLinesWithin($withFooter, $rowCounts, $index) >= $total) {
                    $room = $withFooter;
                }
            }
            $fit = StatementEnvelope::textLinesWithin($room, $rowCounts, $index);
            if ($fit < 1 && $index === 0) {
                $out .= "\014" . ($topMarginLines > 0 ? str_repeat("\n", $topMarginLines) : '');
                $bannerRaw = $continued . "\n\n" . $heading . "\n\n";
                $out .= $indent !== ''
                    ? self::formatTextBodyBlock($bannerRaw, $columns, $indent)
                    : $bannerRaw;
                $pieces = explode("\n", $bannerRaw);
                if ($pieces[array_key_last($pieces)] === '') {
                    array_pop($pieces);
                }
                $count = $topMarginLines;
                foreach ($pieces as $piece) {
                    $count += $piece === '' ? 1 : count(StatementEnvelope::plainTextLines($piece, $columns));
                }
                $room = $pageLines > $count ? $pageLines - $count : 0;
                $withFooter = $room > $footerRows ? $room - $footerRows : 0;
                if (StatementEnvelope::textLinesWithin($withFooter, $rowCounts, $index) >= $total) {
                    $room = $withFooter;
                }
                $fit = StatementEnvelope::textLinesWithin($room, $rowCounts, $index);
            }
            if ($fit < 1) {
                $fit = 1;
            }
            $fit = min($fit, $total - $index);
            for ($shown = 0; $shown < $fit; ++$shown) {
                $out .= $lines[$index + $shown];
                $count += $rowCounts[$index + $shown];
            }
            $index += $fit;
        }
        if (StatementEnvelope::textFooterContinues($count, $footerRows, $pageLines)) {
            $out .= "\014" . ($topMarginLines > 0 ? str_repeat("\n", $topMarginLines) : '');
        }

        return $out . $footer;
    }

    /**
     * Keep a Courier line on the sheet.
     *
     * An amount stays whole. A line that is only too long because of its
     * indent keeps the text and gives up leading spaces first.
     */
    /**
     * Lines to draw for one plain-text row.
     *
     * An amount stays on its line. A line that is only too wide because
     * of its indent keeps the text and gives up leading spaces. Any other
     * line wraps on spaces, the way the stock statement does.
     *
     * @return list<string>
     */
    public static function plainTextLines(string $line, int $columns): array
    {
        if ($columns < 1 || self::displayColumns($line) <= $columns) {
            return [$line];
        }
        // A charge amount that fits once the indent is reduced stays on
        // that row. A message that ends in an amount and is still wider
        // than the sheet wraps, the same way any other wide line does.
        if (Preg::match('/\d+\.\d{2}$/', $line) === 1) {
            $text = ltrim($line);
            if (self::displayColumns($text) <= $columns) {
                $indent = self::displayColumns($line) - self::displayColumns($text);
                $keep = min($indent, $columns - self::displayColumns($text));

                return [str_repeat(' ', $keep) . $text];
            }
        }
        $fitted = self::fitPlainTextLine($line, $columns);
        if (ltrim($fitted) === ltrim($line) && self::displayColumns($fitted) <= $columns) {
            return [$fitted];
        }

        return self::wrapMonospace(ltrim($line), $columns);
    }

    public static function fitPlainTextLine(string $line, int $columns): string
    {
        if ($columns < 1 || self::displayColumns($line) <= $columns) {
            return $line;
        }
        if (Preg::match('/\d+\.\d{2}$/', $line) === 1) {
            return $line;
        }
        $text = ltrim($line);
        $textWidth = self::displayColumns($text);
        if ($textWidth >= $columns) {
            return self::clipDisplay($text, $columns);
        }
        $indent = self::displayColumns($line) - $textWidth;
        $keep = min($indent, $columns - $textWidth);

        return str_repeat(' ', $keep) . $text;
    }

    /**
     * The leading characters of $text that fit in $columns.
     */
    private static function clipDisplay(string $text, int $columns): string
    {
        $out = '';
        $width = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $w = mb_strwidth($ch, 'UTF-8');
            if ($w < 1) {
                $w = 1;
            }
            if ($width + $w > $columns) {
                break;
            }
            $out .= $ch;
            $width += $w;
        }

        return $out;
    }

    /**
     * Detail rows that still fit before the footer.
     *
     * $padTo is the first footer row. Rows already printed are not room.
     */
    public static function textDetailRoom(int $padTo, int $rowsUsed): int
    {
        return max(0, $padTo - $rowsUsed);
    }

    /**
     * The footer starts on the next sheet when the header already used its rows.
     */
    public static function textFooterContinues(int $rowsUsed, int $footerRows, ?int $pageLines = null): bool
    {
        $limit = $pageLines ?? self::textPageLines();

        return $rowsUsed + $footerRows > $limit;
    }

    /**
     * True when Globals names a paper size mPDF can construct.
     */
    public static function paperIsSupported(): bool
    {
        return self::pageSizeInches() !== null;
    }

    /**
     * True when this envelope's paper, or Globals when none was passed, can be measured.
     */
    public function sheetCanBeMeasured(): bool
    {
        return self::pageSizeInches($this->explicitPaper()) !== null;
    }

    /**
     * The paper size stored in Globals.
     *
     * Letter is used only when no size is stored. A nonempty value is
     * returned as stored, including a size this site cannot print.
     */
    public static function sheetFormat(): string
    {
        try {
            $raw = OEGlobalsBag::getInstance()->get('pdf_size');
        } catch (\RuntimeException) {
            return 'LETTER';
        }
        if (!is_string($raw) || $raw === '') {
            return 'LETTER';
        }

        return $raw;
    }

    /**
     * Width and height of the PDF paper, in inches.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function pageSizeInches(?string $paper = null): ?array
    {
        $pdf = self::measurePdf($paper ?? self::sheetFormat());
        if ($pdf === null) {
            return null;
        }
        $widthMm = $pdf->w;
        $heightMm = $pdf->h;
        if (
            (!is_int($widthMm) && !is_float($widthMm))
            || (!is_int($heightMm) && !is_float($heightMm))
            || $widthMm <= 0
            || $heightMm <= 0
        ) {
            return null;
        }
        return [$widthMm / 25.4, $heightMm / 25.4];
    }

    /**
     * One mPDF instance per paper size, used only to measure type.
     * An unknown size is remembered as unsupported and is not replaced with Letter.
     */

    /**
     * Names mPDF 8.2 will construct. MpdfException extends ErrorException,
     * so an unknown size is rejected here instead of being caught.
     *
     * @var list<string>
     */
    private const PAGE_FORMATS = [
        '4A0', '2A0', 'A0', 'A1', 'A2', 'A3', 'A4', 'A5', 'A6', 'A7', 'A8', 'A9', 'A10',
        'B0', 'B1', 'B2', 'B3', 'B4', 'B5', 'B6', 'B7', 'B8', 'B9', 'B10',
        'C0', 'C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10',
        'RA0', 'RA1', 'RA2', 'RA3', 'RA4', 'SRA0', 'SRA1', 'SRA2', 'SRA3', 'SRA4',
        'LETTER', 'LEGAL', 'LEDGER', 'TABLOID', 'EXECUTIVE', 'FOLIO', 'B', 'A', 'DEMY', 'ROYAL',
    ];

    private static function pageFormatIsKnown(string $format): bool
    {
        return in_array(strtoupper($format), self::PAGE_FORMATS, true);
    }

    private static function measurePdf(string $format): ?\Mpdf\Mpdf
    {
        /** @var array<string, \Mpdf\Mpdf> $cache */
        static $cache = [];
        /** @var array<string, true> $unsupported */
        static $unsupported = [];
        if (isset($unsupported[$format])) {
            return null;
        }
        if (!self::pageFormatIsKnown($format)) {
            $unsupported[$format] = true;
            return null;
        }
        $cache[$format] ??= new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'default_font' => self::WINDOW_FONT,
            'tempDir' => (new CacheDirectory())->for('openemr-mpdf'),
        ]);

        return $cache[$format];
    }
}
