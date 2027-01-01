<?php

/**
 * Envelope window presets and address fitting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\StatementEnvelope;
use OpenEMR\Billing\TextWindowProblem;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class StatementEnvelopeTest extends TestCase
{
    /**
     * Default profile leaves the stock statement layout unchanged.
     */
    public function testDefaultIsNotWindowed(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_DEFAULT);
        $this->assertFalse($env->isWindowed());
        $this->assertNull($env->geometry());
        $this->assertSame('', $env->windowCss());
        $this->assertSame('', $env->windowHtml('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']));
    }

    /**
     * #9 cut is 3/8 from the left; return 1-3/16 x 3-1/2.
     */
    public function testHash9UsesThreeEighthsLeftCut(): void
    {
        $g = (new StatementEnvelope(StatementEnvelope::PROFILE_HASH9))->geometry();
        $this->assertNotNull($g);
        $this->assertEqualsWithDelta(0.375, $g->left, 0.0001);
        // Letter third rests on the envelope bottom: 11/3 - (2 + 1-3/16).
        $this->assertEqualsWithDelta((11.0 / 3.0) - (2.0 + 1.1875), $g->returnWindow->top, 0.0001);
        $this->assertEqualsWithDelta(1.1875, $g->returnWindow->h, 0.0001);
        $this->assertEqualsWithDelta(3.5, $g->returnWindow->w, 0.0001);
        $this->assertEqualsWithDelta((11.0 / 3.0) - (0.5 + 1.0), $g->to->top, 0.0001);
        $this->assertEqualsWithDelta(1.0, $g->to->h, 0.0001);
        $this->assertEqualsWithDelta(4.0, $g->to->w, 0.0001);
        $this->assertEqualsWithDelta(11.0 / 3.0, $g->panel, 0.0001);
    }

    /**
     * #10 cut is 1/2 from the left; return 1 x 3-1/2.
     */
    public function testHash10UsesHalfInchLeftCut(): void
    {
        $g = (new StatementEnvelope(StatementEnvelope::PROFILE_HASH10))->geometry();
        $this->assertNotNull($g);
        $this->assertEqualsWithDelta(0.5, $g->left, 0.0001);
        $this->assertEqualsWithDelta((11.0 / 3.0) - (2.5 + 1.0), $g->returnWindow->top, 0.0001);
        $this->assertEqualsWithDelta(1.0, $g->returnWindow->h, 0.0001);
        $this->assertEqualsWithDelta(3.5, $g->returnWindow->w, 0.0001);
        $this->assertEqualsWithDelta((11.0 / 3.0) - (0.75 + 1.375), $g->to->top, 0.0001);
        $this->assertEqualsWithDelta(1.375, $g->to->h, 0.0001);
        $this->assertEqualsWithDelta(4.0, $g->to->w, 0.0001);
    }

    /**
     * 1 in = 2.54 cm exactly (127/50).
     */
    public function testCentimetersConvertToInches(): void
    {
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::centimetersToInches(2.54), 0.000001);
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::centimetersToInches(0.9525), 0.000001);
        $this->assertEqualsWithDelta(3.875, StatementEnvelope::centimetersToInches(9.8425), 0.000001);
    }

    /**
     * parseLength honors an explicit unit and a unit written in the text.
     */
    public function testParseLengthReadsCentimeters(): void
    {
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::parseLength('2.54', 'cm'), 0.000001);
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::parseLength('2.54 cm', 'in'), 0.000001);
        $this->assertEqualsWithDelta(3.875, StatementEnvelope::parseLength('9.8425', 'cm'), 0.000001);
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::parseLength('3/8', 'in'), 0.000001);
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::parseLength('1"', 'cm'), 0.000001);
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::parseLength('2.54cm', 'in'), 0.000001);
        $this->assertEqualsWithDelta(1.0, StatementEnvelope::parseLength('2.54cm.', 'in'), 0.000001);
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::parseLength('3/8in', 'cm'), 0.000001);
        $this->assertNull(StatementEnvelope::parseLength('0inch2', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('3 in cm', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('3 in. cm', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('9 cm"', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('3cm in', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('1"2', 'in'));
        $this->assertNull(StatementEnvelope::parseLength('1"cm', 'in'));
        $this->assertNull(StatementEnvelope::parseInch('1"cm'));
        $this->assertNull(StatementEnvelope::parseInch('3cminch'));
        $this->assertNull(StatementEnvelope::parseInch('0x10'));
    }

    /**
     * Carton fractions such as 3/8 and 1-3/16 parse to inches.
     */
    public function testParseInchReadsBoxFractions(): void
    {
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::parseInch('3/8'), 0.0001);
        $this->assertEqualsWithDelta(0.5, StatementEnvelope::parseInch('1/2'), 0.0001);
        $this->assertEqualsWithDelta(1.1875, StatementEnvelope::parseInch('1-3/16'), 0.0001);
        $this->assertEqualsWithDelta(3.875, StatementEnvelope::parseInch('3 7/8'), 0.0001);
        $this->assertEqualsWithDelta(3.5, StatementEnvelope::parseInch('3-1/2'), 0.0001);
        $this->assertEqualsWithDelta(2.0, StatementEnvelope::parseInch('2'), 0.0001);
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::parseInch('0.375'), 0.0001);
        $this->assertEqualsWithDelta(1.1875, StatementEnvelope::parseInch('1.1875'), 0.0001);
        $this->assertNull(StatementEnvelope::parseInch(''));
        $this->assertNull(StatementEnvelope::parseInch('1/0'));
        $this->assertNull(StatementEnvelope::parseInch('1-3/0'));
        $this->assertNull(StatementEnvelope::parseInch('3 1/0'));
        $this->assertEqualsWithDelta(0.375, StatementEnvelope::parseInch('3/8in'), 0.0001);
        $this->assertEqualsWithDelta(1.1875, StatementEnvelope::parseInch('1-3/16 in'), 0.0001);
        $this->assertEqualsWithDelta(2.54, StatementEnvelope::parseInch('2.54cm'), 0.0001);
        $this->assertNull(StatementEnvelope::parseInch('0inch2'));
    }

    /**
     * Custom carton numbers can reproduce the #9 cut; empty or partial custom is not windowed.
     */
    public function testCustomCartonNumbersMatchHash9Cut(): void
    {
        $hash9 = StatementEnvelope::presetHash9();
        $this->assertNotNull($hash9);
        $legacy = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $lg = $legacy->geometry();
        $this->assertNotNull($lg);
        $this->assertEqualsWithDelta($hash9->returnWindow->top, $lg->returnWindow->top, 0.0001);
        $this->assertEqualsWithDelta($hash9->to->top, $lg->to->top, 0.0001);
        $this->assertEqualsWithDelta($hash9->left, $lg->left, 0.0001);

        $cm = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'units' => 'cm',
            'envelope_height' => '9.8425',
            'return_height' => '3.0163',
            'return_width' => '8.89',
            'return_left' => '0.9525',
            'return_bottom' => '5.08',
            'to_height' => '2.54',
            'to_width' => '10.16',
            'to_left' => '0.9525',
            'to_bottom' => '1.27',
        ]);
        $cg = $cm->geometry();
        $this->assertNotNull($cg);
        $this->assertEqualsWithDelta($hash9->left, $cg->left, 0.001);
        $this->assertEqualsWithDelta($hash9->returnWindow->top, $cg->returnWindow->top, 0.001);

        $empty = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'return_width' => 0,
        ]);
        $this->assertNull($empty->geometry());
        $this->assertFalse($empty->isWindowed());

        $partial = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'to_height' => '1',
            'to_width' => '4',
        ]);
        $this->assertNull($partial->geometry());
        $this->assertFalse($partial->isWindowed());
    }

    /**
     * Long address lines wrap and shrink to fit the window.
     */
    public function testLongLineWrapsAndShrinks(): void
    {
        $long = 'Northwest Heart Institute of North Dakota Billing Office Suite';
        [$pt, $lines] = StatementEnvelope::fitLines([$long], 3.4, 1.0, 16.0);
        $this->assertNotEmpty($lines);
        $this->assertLessThanOrEqual(16.0, $pt);
        $this->assertGreaterThanOrEqual(StatementEnvelope::MIN_ADDRESS_PT, $pt);
        $joined = implode(' ', $lines);
        $this->assertStringContainsString('Northwest', $joined);
        $this->assertGreaterThan(1, count($lines));
    }

    /**
     * Window HTML escapes address text and uses table rows, not absolute positioning.
     */
    public function testWindowHtmlEscapesAndIsFirstPageOnly(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $html = $env->windowHtml('Clinic & Co', "1 Main\nSte 2", 'Town, ND, 00000', ['Pat <X>']);
        $this->assertStringContainsString('stmt-env-windows', $html);
        $this->assertStringContainsString('Clinic &amp; Co', $html);
        $this->assertStringContainsString('Pat &lt;X&gt;', $html);
        $this->assertStringContainsString('text-align:left', $html);
        $this->assertStringNotContainsString('text-align:center', $html);
        $this->assertStringNotContainsString('position:absolute', $html);
        $this->assertStringNotContainsString('<html', $html);
        $css = $env->windowCss();
        $this->assertStringContainsString('sheet-size: ' . StatementEnvelope::sheetFormat(), $css);
        $this->assertStringContainsString('.stmt-env-sheet + .stmt-env-sheet { page-break-before: always; }', $css);
    }

    /**
     * Custom windows that miss the page or invert the spacers are rejected.
     */
    public function testCustomGeometryRejectsWindowsThatMissThePage(): void
    {
        $tooWide = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '9',
            'return_left' => '0',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNull($tooWide->geometry());

        $inverted = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '0',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '2',
        ]);
        $this->assertNull($inverted->geometry());
    }

    public function testRoundingDoesNotRejectTheSmallestWindow(): void
    {
        $custom = [
            'envelope_height' => '3-7/8',
            'return_height' => '1',
            'return_width' => '0.268591',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ];
        $this->assertNotNull((new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom))->geometry());

        $custom['return_width'] = '0.26';
        $this->assertNull((new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom))->geometry());
    }

    /**
     * A centimeter value that rounds a hair under 2 2/3 inches still fits.
     */
    public function testCentimeterRoundingStillFitsTheSameWindow(): void
    {
        $inches = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2 2/3',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $cm = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'units' => 'cm',
            'envelope_height' => '9.8425',
            'return_height' => '2.54',
            'return_width' => '8.89',
            'return_left' => '0.9525',
            'return_bottom' => '1016/150',
            'to_height' => '2.54',
            'to_width' => '10.16',
            'to_left' => '0.9525',
            'to_bottom' => '1.27',
        ]);
        $rounded = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '6.773333cm',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNotNull($inches->geometry());
        $this->assertNotNull($cm->geometry());
        $this->assertNotNull($rounded->geometry());
    }

    /**
     * One unspaced token wider than the window is split at character boundaries.
     */
    public function testFitLinesSplitsUnspacedToken(): void
    {
        $token = str_repeat('W', 80);
        [$pt, $lines] = StatementEnvelope::fitLines([$token], 3.4, 1.0, 16.0);
        $this->assertGreaterThan(1, count($lines));
        $this->assertSame($token, implode('', $lines));
        $this->assertGreaterThanOrEqual(StatementEnvelope::MIN_ADDRESS_PT, $pt);
    }

    /**
     * Remit address prefers facility mailing fields over the physical street.
     */
    public function testFacilityRemitAddrPrefersMailing(): void
    {
        [$street, $csz] = StatementEnvelope::facilityRemitAddr([
            'street' => '1 Physical',
            'city' => 'Town',
            'state' => 'ND',
            'postal_code' => '00000',
            'mail_street' => 'PO Box 9',
            'mail_street2' => 'Ste 2',
            'mail_city' => 'Mailtown',
            'mail_state' => 'ND',
            'mail_zip' => '11111',
        ]);
        $this->assertSame("PO Box 9\nSte 2", $street);
        $this->assertSame('Mailtown, ND, 11111', $csz);
        $indented = StatementEnvelope::indentTextRemit($street);
        $this->assertSame("PO Box 9\n" . str_repeat(' ', StatementEnvelope::TEXT_REMIT_COL) . 'Ste 2', $indented);
        $this->assertSame('1 Main', StatementEnvelope::indentTextRemit('1 Main'));
    }

    /**
     * A partial mailing address does not hide a complete physical address.
     */
    public function testFacilityRemitAddrFallsBackWhenMailingIsIncomplete(): void
    {
        [$street, $csz] = StatementEnvelope::facilityRemitAddr([
            'street' => '1 Physical',
            'city' => 'Town',
            'state' => 'ND',
            'postal_code' => '00000',
            'mail_street' => 'PO Box 9',
            'mail_city' => '',
            'mail_state' => 'ND',
            'mail_zip' => '',
        ]);
        $this->assertSame('1 Physical', $street);
        $this->assertSame('Town, ND, 00000', $csz);
    }

    /**
     * Plain-text address block left-pads to the window from-left measurement.
     */
    public function testTextAddressBlockUsesGeometryLeftPad(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $block = $env->textAddressBlock('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']);
        $this->assertStringContainsString('Clinic', $block['text']);
        $this->assertStringContainsString('Pat', $block['text']);
        $this->assertGreaterThan(10, $block['lines']);
        $this->assertMatchesRegularExpression('/^ {3,}Clinic/m', $block['text']);
    }

    /**
     * Recipient text starts at to.top plus the window inset for both short and long remit addresses.
     */
    public function testTextAddressBlockPinsRecipientToWindowTop(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $g = $env->geometry();
        $this->assertNotNull($g);
        $lpi = 6.0;
        $toStart = (int) ceil(($g->to->top + StatementEnvelope::WINDOW_INSET_IN) * $lpi);
        $panelLines = (int) round($g->panel * $lpi);
        $indexOf = static function (string $text, string $needle): int {
            foreach (explode("\n", $text) as $i => $line) {
                if (str_contains($line, $needle)) {
                    return $i;
                }
            }
            return -1;
        };

        $short = $env->textAddressBlock('Clinic', '', '', ['Pat']);
        $long = $env->textAddressBlock('Clinic', "1 Main\nSuite 200", 'Town, ND, 00000', ['Pat']);
        $this->assertSame($toStart, $indexOf($short['text'], 'Pat'));
        $this->assertSame($toStart, $indexOf($long['text'], 'Pat'));
        $this->assertSame($panelLines, $short['lines']);
        $this->assertSame($panelLines, $long['lines']);
    }

    /**
     * Wrapped lines that still miss the window height clip at 8 pt to whole lines.
     */
    public function testFitLinesClipsToWindowAtEightPoint(): void
    {
        $lines = [];
        for ($i = 0; $i < 20; $i++) {
            $lines[] = 'Line ' . $i . ' ' . str_repeat('x', 12);
        }
        [$pt, $fitted] = StatementEnvelope::fitLines($lines, 3.4, 0.35, 16.0);
        $this->assertEqualsWithDelta(StatementEnvelope::MIN_ADDRESS_PT, $pt, 0.0001);
        $this->assertNotEmpty($fitted);
        $h = count($fitted) * ($pt / 72.0);
        $this->assertLessThanOrEqual(0.35 + 0.0001, $h);
        $this->assertLessThan(count($lines), count($fitted));
        foreach ($fitted as $ln) {
            $this->assertStringNotContainsString('...', $ln);
        }
    }

    /**
     * When lines are dropped, the last wrapped line (city / postcode) is kept.
     */
    public function testFitLinesKeepsLastLineWhenClipping(): void
    {
        $lines = [
            'Northwest Heart Institute',
            'PO Box 9',
            'Ste 200',
            'Bismarck ND 58501',
        ];
        [$pt, $fitted] = StatementEnvelope::fitLines($lines, 3.4, 0.12, 16.0);
        $this->assertEqualsWithDelta(StatementEnvelope::MIN_ADDRESS_PT, $pt, 0.0001);
        $this->assertSame(['Bismarck ND 58501'], $fitted);
    }

    /**
     * A custom window shorter than one 8 pt line plus inset is not windowed.
     */
    public function testCustomGeometryRejectsWindowShorterThanMinType(): void
    {
        $tiny = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '0.15',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNull($tiny->geometry());
    }

    /**
     * A custom window narrower than one 8 pt glyph plus inset is not windowed.
     */
    public function testCustomGeometryRejectsWindowNarrowerThanMinGlyph(): void
    {
        $tiny = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '0.01',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNull($tiny->geometry());
    }

    /**
     * Custom to_left pads the recipient independently of the return window.
     */
    public function testTextAddressBlockUsesRecipientLeft(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '1',
            'to_bottom' => '1/2',
        ]);
        $block = $env->textAddressBlock('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']);
        $this->assertMatchesRegularExpression('/^ {3,5}Clinic/m', $block['text']);
        $this->assertMatchesRegularExpression('/^ {9,11}Pat/m', $block['text']);
    }

    /**
     * Long plain-text remit and recipient lines wrap inside their windows.
     */
    public function testTextAddressBlockWrapsLongLines(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $g = $env->geometry();
        $this->assertNotNull($g);
        $inset = StatementEnvelope::WINDOW_INSET_IN;
        $maxReturn = (int) floor((($g->returnWindow->w - 2.0 * $inset) * 10.0) + 1e-9);
        $maxTo = (int) floor((($g->to->w - 2.0 * $inset) * 10.0) + 1e-9);
        $returnToken = str_repeat('R', 80);
        $toToken = str_repeat('P', 80);
        $block = $env->textAddressBlock('Clinic', $returnToken, 'Town, ND, 00000', [$toToken]);
        $returnLines = 0;
        $toLines = 0;
        foreach (explode("\n", $block['text']) as $line) {
            $content = ltrim($line);
            if (str_starts_with($content, 'R')) {
                ++$returnLines;
                $this->assertLessThanOrEqual($maxReturn, mb_strlen($content, 'UTF-8'));
            }
            if (str_starts_with($content, 'P')) {
                ++$toLines;
                $this->assertLessThanOrEqual($maxTo, mb_strlen($content, 'UTF-8'));
            }
        }
        $this->assertGreaterThan(1, $returnLines);
        $this->assertGreaterThan(1, $toLines);
        $this->assertNotSame($maxReturn, $maxTo);
    }

    /**
     * An unspaced UTF-8 token splits on characters, not bytes.
     */
    public function testFitLinesSplitsUnspacedUtf8Token(): void
    {
        $token = str_repeat('緯', 40);
        [$pt, $lines] = StatementEnvelope::fitLines([$token], 3.4, 1.0, 16.0);
        $this->assertGreaterThan(1, count($lines));
        $this->assertSame($token, implode('', $lines));
        foreach ($lines as $ln) {
            $this->assertTrue(mb_check_encoding($ln, 'UTF-8'));
        }
        $this->assertGreaterThanOrEqual(StatementEnvelope::MIN_ADDRESS_PT, $pt);
    }

    /**
     * None keeps the physical remit address. A window uses a complete mailing address.
     */
    public function testRemitLinesStayPhysicalUntilAWindowIsSelected(): void
    {
        $row = [
            'street' => '100 Main Street',
            'city' => 'Montpelier',
            'state' => 'VT',
            'postal_code' => '05602',
            'mail_street' => 'PO Box 4242',
            'mail_city' => 'Burlington',
            'mail_state' => 'VT',
            'mail_zip' => '05401',
        ];
        $this->assertSame(
            ['100 Main Street', 'Montpelier, VT, 05602'],
            StatementEnvelope::remitLines($row, false)
        );
        $this->assertSame(
            ['PO Box 4242', 'Burlington, VT, 05401'],
            StatementEnvelope::remitLines($row, true)
        );
    }

    /**
     * Blank custom is a broken setup. None and a preset are not.
     */
    public function testBlankCustomIsMisconfigured(): void
    {
        $none = new StatementEnvelope(StatementEnvelope::PROFILE_DEFAULT);
        $preset = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $blank = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, []);
        $this->assertFalse($none->isMisconfigured());
        $this->assertFalse($preset->isMisconfigured());
        $this->assertTrue($blank->isMisconfigured());
        $this->assertFalse($blank->isWindowed());
    }

    /**
     * A window that sticks out of the envelope is not printed as the stock layout.
     */
    public function testCustomGeometryRejectsAWindowPastTheEnvelope(): void
    {
        $past = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '2',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '3',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNull($past->geometry());
        $this->assertTrue($past->isMisconfigured());
    }

    /**
     * A saved invoice is its own document, so it starts on page one with the window CSS.
     */
    public function testIndividualDocumentStartsOnPageOneWithTheWindowCss(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $later = '<div class="stmt-env-sheet stmt-env-sheet-b">later</div>';
        $html = $env->individualDocument($later);
        $css = $env->windowCss();
        if ($css === '') {
            $this->fail('A #9 envelope produced no window CSS');
        }
        $this->assertStringStartsWith($css, $html);
        $this->assertStringNotContainsString('page-break-before:always', $html);
        $this->assertStringContainsString('later', $html);

        $again = $env->individualDocument($html);
        $this->assertSame(1, substr_count($again, '<style>'));

        $this->assertSame('not a sheet', $env->individualDocument('not a sheet'));
    }

    /**
     * #9 and #10 follow the PDF paper size instead of a fixed letter sheet.
     */
    public function testHash9FollowsThePdfPaperSize(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        OEGlobalsBag::getInstance()->set('pdf_size', 'A4');
        try {
            $g = StatementEnvelope::presetHash9();
            $this->assertNotNull($g);
            $this->assertEqualsWithDelta(210 / 25.4, $g->pageW, 0.01);
            $this->assertEqualsWithDelta(297 / 25.4, $g->pageH, 0.01);
            $this->assertEqualsWithDelta($g->pageH / 3.0, $g->panel, 0.0001);
        } finally {
            self::restorePdfSize($had, $previous);
        }
        $this->assertSame($had, OEGlobalsBag::getInstance()->has('pdf_size'));
        if (!$had) {
            $this->assertNull(OEGlobalsBag::getInstance()->get('pdf_size'));
        }
    }

    /**
     * A #9 or #10 cut that starts above an A5 sheet is not a window.
     */
    public function testPresetThatDoesNotFitThePaperIsMisconfigured(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
        try {
            $hash9 = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
            $this->assertNull($hash9->geometry());
            $this->assertFalse($hash9->isWindowed());
            $this->assertTrue($hash9->isMisconfigured());
            $this->assertSame('', $hash9->windowHtml('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']));

            $hash10 = new StatementEnvelope(StatementEnvelope::PROFILE_HASH10);
            $this->assertNull($hash10->geometry());
            $this->assertTrue($hash10->isMisconfigured());
        } finally {
            self::restorePdfSize($had, $previous);
        }
        $this->assertSame($had, OEGlobalsBag::getInstance()->has('pdf_size'));
    }

    public function testTextPageLinesFollowThePaperHeight(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'LETTER');
            $this->assertSame(65, StatementEnvelope::textPageLines());
            $this->assertSame(85, StatementEnvelope::textPageColumns());
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $this->assertSame(49, StatementEnvelope::textPageLines());
            $this->assertSame(58, StatementEnvelope::textPageColumns());
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testFitColumnsStopsOnACharacterBoundary(): void
    {
        $text = str_repeat('A', 37) . 'é';
        $fitted = StatementEnvelope::fitColumns($text, 38);
        $this->assertTrue(mb_check_encoding($fitted, 'UTF-8'));
        $this->assertStringEndsWith('é', rtrim($fitted));
        $this->assertSame(38, mb_strwidth($fitted, 'UTF-8'));

        $wide = StatementEnvelope::fitColumns(str_repeat('緯', 20), 5);
        $this->assertTrue(mb_check_encoding($wide, 'UTF-8'));
        $this->assertSame(4, mb_strwidth(rtrim($wide), 'UTF-8'));
    }

    public function testShortRecipientWindowStillPrintsHtml(): void
    {
        $custom = self::defaultCarton();
        $custom['to_height'] = '0.33';
        $custom['to_bottom'] = '0.51';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);
        $this->assertNotNull($env->geometry());
        $this->assertNotNull($env->textWindowProblem());
        $html = $env->windowHtml('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']);
        $this->assertNotSame('', $html);
        $this->assertStringContainsString('Pat', $html);
        $block = $env->textAddressBlock('Clinic', '1 Main', 'Town, ND, 00000', ['Pat']);
        $this->assertStringNotContainsString('Pat', $block['text']);
    }

    public function testFoldedLegalSheetDoesNotFitTheDefaultEnvelope(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'LETTER');
            $letter = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, self::defaultCarton());
            $this->assertNotNull($letter->geometry());
            $this->assertNull($letter->textWindowProblem());

            OEGlobalsBag::getInstance()->set('pdf_size', 'LEGAL');
            $legal = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, self::defaultCarton());
            $this->assertNull($legal->geometry());
            $this->assertTrue($legal->isMisconfigured());
            $hash9 = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
            $this->assertNull($hash9->geometry());
            $this->assertTrue($hash9->isMisconfigured());
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testUnsupportedPaperIsRefusedInsteadOfLetter(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        OEGlobalsBag::getInstance()->set('pdf_size', 'A99');
        try {
            $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
            $this->assertFalse($env->sheetCanBeMeasured());
            $this->assertNull($env->geometry());
            $this->assertTrue($env->isMisconfigured());
            $this->assertSame(1, StatementEnvelope::textPageLines());
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }


    /**
     * A start column rounded down would sit left of the inset. The line ends at the right inset.
     */
    public function testWindowTypeUsesTheEnvelopePaperWhenTheGlobalCannotBeMeasured(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        OEGlobalsBag::getInstance()->set('pdf_size', 'A99');
        try {
            $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9, [], 'LETTER');
            $this->assertNotNull($env->geometry());
            $html = $env->windowHtml('Clinic', '1 Main', 'Town, ND, 00000', [str_repeat('M', 80)]);
            $this->assertStringContainsString('<br', $html);
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testPlainTextStaysInsideBothInsets(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '0.46',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '0.46',
            'to_bottom' => '1/2',
        ]);
        $g = $env->geometry();
        $this->assertNotNull($g);
        $block = $env->textAddressBlock('Clinic', str_repeat('R', 80), 'Town', [str_repeat('P', 80)]);
        $this->assertStringContainsString('Clinic', $block['text']);
        $this->assertMatchesRegularExpression('/^ *P/m', $block['text']);
        $inset = StatementEnvelope::WINDOW_INSET_IN;
        $checked = 0;
        foreach (explode("\n", $block['text']) as $lineIndex => $line) {
            $content = ltrim($line);
            $isReturn = str_starts_with($content, 'R') || $content === 'Clinic' || $content === 'Town';
            $isRecipient = str_starts_with($content, 'P');
            if (!$isReturn && !$isRecipient) {
                continue;
            }
            $box = $isReturn ? $g->returnWindow : $g->to;
            $pad = strlen($line) - strlen($content);
            $left = ($box->left + $inset) * 10.0;
            $right = ($box->left + $box->w - $inset) * 10.0;
            $this->assertGreaterThanOrEqual($left - 0.001, $pad);
            $this->assertLessThanOrEqual($right + 0.001, $pad + mb_strlen($content, 'UTF-8'));
            $baselineIn = ($lineIndex + 1) / 6.0;
            $this->assertLessThanOrEqual($box->top + $box->h - $inset + 1e-6, $baselineIn);
            ++$checked;
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function testTextWindowFitRejectsARecipientWindowWithNoColumns(): void
    {
        $custom = self::defaultCarton();
        $custom['to_width'] = '0.27';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);
        $this->assertNotNull($env->geometry());
        $this->assertNotNull($env->textWindowProblem());
        $short = $env->textAddressBlock('Clinic', '9 Clinic St', 'Town, ND 11111', ['Pat Patient']);
        $this->assertStringNotContainsString('Pat Patient', $short['text']);
    }

    public function testWindowedChargeHeadingUsesTheDetailColumns(): void
    {
        $heading = StatementEnvelope::textChargeHeading('Visit Date', 'Description', 'Amount', 85);

        $this->assertSame(85, strlen($heading));
        $this->assertStringStartsWith('Visit Date  ', $heading);
        $this->assertStringEndsWith('  Amount', $heading);
    }

    public function testAWideCharacterStaysInsideTheSheet(): void
    {
        $lines = StatementEnvelope::plainTextLines(str_repeat('緯', 43), 85);

        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $line) {
            $width = 0;
            foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
                $w = mb_strwidth($ch, 'UTF-8');
                $width += $w < 1 ? 1 : $w;
            }
            $this->assertLessThanOrEqual(85, $width);
        }
    }

    public function testALongChargeHeadingStaysOnTheSheet(): void
    {
        $line = StatementEnvelope::textChargeHeading('Fecha de visita', 'Descripción', 'Cantidad', 58);
        $width = 0;
        foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
            $w = mb_strwidth($ch, 'UTF-8');
            $width += $w < 1 ? 1 : $w;
        }
        $this->assertLessThanOrEqual(58, $width);
    }

    public function testDetailRoomIsTheRowsLeftBeforeTheFooter(): void
    {
        $this->assertSame(2, StatementEnvelope::textDetailRoom(42, 40));
        $this->assertSame(0, StatementEnvelope::textDetailRoom(42, 42));
        $this->assertSame(0, StatementEnvelope::textDetailRoom(42, 50));
    }

    public function testDetailLinesStayInsideTheSheetBudget(): void
    {
        $rows = [1, 1, 1];
        $this->assertSame(2, StatementEnvelope::textLinesWithin(2, $rows, 0));
        $this->assertSame(0, StatementEnvelope::textLinesWithin(0, $rows, 0));
        $this->assertSame(2, StatementEnvelope::textLinesWithin(2, [1, 1], 0));
        $this->assertSame(1, StatementEnvelope::textLinesWithin(2, $rows, 2));
    }

    public function testTheDescenderKeepsAReturnBaselineOffTheGlass(): void
    {
        $custom = self::defaultCarton();
        $custom['return_height'] = '0.40';
        $custom['return_bottom'] = '2';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);

        $this->assertNotNull($env->geometry());
        $this->assertSame(TextWindowProblem::ReturnWindow, $env->textWindowProblem());
        $this->assertFalse($env->remitFits('Clinic', '', ''));

        $taller = $custom;
        $taller['return_height'] = '0.57';
        $cleared = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $taller);
        $this->assertTrue($cleared->remitFits('Clinic', '', ''));
        $this->assertFalse($cleared->remitFits('Clinic', 'PO Box 9', 'Town, ND 00000'));
    }

    public function testHash9HoldsAThreeLineReturnAddress(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);

        $this->assertTrue($env->remitFits('Clinic', 'PO Box 9', 'Town, ND 00000'));
    }

    public function testABaselineOnTheGlassIsNotATextRow(): void
    {
        $custom = self::defaultCarton();
        $custom['to_height'] = '0.37';
        $custom['to_bottom'] = '0.50';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);

        $this->assertNotNull($env->geometry());
        $this->assertNotNull($env->textWindowProblem());
        $short = $env->textAddressBlock('Clinic', '9 Clinic St', 'Town, ND 11111', ['Pat Patient']);
        $this->assertStringNotContainsString('Pat Patient', $short['text']);
        $tallerCarton = $custom;
        $tallerCarton['to_height'] = '0.55';
        $taller = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $tallerCarton);
        $fitted = $taller->textAddressBlock('Clinic', '9 Clinic St', 'Town, ND 11111', ['Pat Patient']);
        $this->assertStringContainsString('Pat Patient', $fitted['text']);
    }

    public function testAOneLineWindowIsNotADeliveryAddress(): void
    {
        $custom = self::defaultCarton();
        $custom['to_height'] = '0.45';
        $custom['to_bottom'] = '0.55';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);
        $block = $env->textAddressBlock(
            'Clinic',
            '9 Clinic St',
            'Town, ND, 11111',
            ['Pat Patient', '1 Main', 'Town, ND, 00000']
        );

        $this->assertTrue($env->geometry() === null || $env->textWindowProblem() !== null);
        $this->assertSame(TextWindowProblem::RecipientWindow, $env->textWindowProblem());
        $this->assertStringContainsString('9 Clinic St', $block['text']);
        $this->assertStringNotContainsString('Pat Patient', $block['text']);
        $this->assertStringNotContainsString('1 Main', $block['text']);
        $this->assertStringNotContainsString('Town, ND, 00000', $block['text']);
    }

    public function testHash9StillHoldsADeliveryAddress(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);

        $this->assertTrue($env->geometry() !== null && $env->textWindowProblem() === null);
    }

    public function testTheFooterContinuesWhenItDoesNotFitUnderTheHeader(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $this->assertTrue(StatementEnvelope::textFooterContinues(35, 25));
            OEGlobalsBag::getInstance()->set('pdf_size', 'LETTER');
            $this->assertFalse(StatementEnvelope::textFooterContinues(40, 10));
            $this->assertTrue(StatementEnvelope::textFooterContinues(12, 2, 12));
            $this->assertFalse(StatementEnvelope::textFooterContinues(10, 2, 12));
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testAReturnWindowWithNoTextRowIsRefused(): void
    {
        $custom = self::defaultCarton();
        $custom['return_height'] = '0.27';
        $custom['return_bottom'] = '2.05';
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);
        $html = $env->windowHtml('Clinic', '9 Clinic St', 'Town, ND, 11111', ['Pat Patient', '1 Main', 'Town']);

        $this->assertNotNull($env->geometry());
        $this->assertSame(TextWindowProblem::ReturnWindow, $env->textWindowProblem());
        $this->assertNotSame('', $html);
        $this->assertStringContainsString('Pat Patient', $html);
    }

    public function testAPunctuatedPaperSizeIsNotTreatedAsLetter(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'Letter!');
            $this->assertSame('Letter!', StatementEnvelope::sheetFormat());
            $this->assertFalse((new StatementEnvelope(StatementEnvelope::PROFILE_DEFAULT))->sheetCanBeMeasured());

            OEGlobalsBag::getInstance()->remove('pdf_size');
            $this->assertSame('LETTER', StatementEnvelope::sheetFormat());
            $this->assertTrue((new StatementEnvelope(StatementEnvelope::PROFILE_DEFAULT))->sheetCanBeMeasured());
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testPortalTextStaysOffTheEnvelope(): void
    {
        $windowed = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $stock = new StatementEnvelope(StatementEnvelope::PROFILE_DEFAULT);

        $this->assertFalse($windowed->usesWindowedText(true));
        $this->assertTrue($windowed->usesWindowedText(false));
        $this->assertFalse($stock->usesWindowedText(false));
    }

    public function testAWrappedCityLineReservesAnotherHeaderRow(): void
    {
        $short = 'Town, ND 00000 Total: 1.00';
        $this->assertSame(20, StatementEnvelope::textHeaderRows(2, $short));

        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $long = sprintf('%-30s %-s: %-s', str_repeat('Cityname ', 8), 'Total amount due', '100.00');
            $rows = count(StatementEnvelope::plainTextLines($long, StatementEnvelope::textBodyColumns()));
            $this->assertGreaterThan(1, $rows);
            $this->assertSame(2 + 17 + $rows, StatementEnvelope::textHeaderRows(2, $long));
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testAShortSheetIsNotDescribedAsTooTall(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $had = $bag->has('pdf_size');
        $previous = $had ? $bag->get('pdf_size') : null;
        try {
            OEGlobalsBag::getInstance()->set('pdf_size', 'A5');
            $this->assertSame('short', (new StatementEnvelope(StatementEnvelope::PROFILE_HASH9))->presetPaperReason());
            OEGlobalsBag::getInstance()->set('pdf_size', 'A4');
            $this->assertSame('tall', (new StatementEnvelope(StatementEnvelope::PROFILE_HASH9))->presetPaperReason());
        } finally {
            self::restorePdfSize($had, $previous);
        }
    }

    public function testTheWindowedHtmlHeadingMatchesTheDetailColumns(): void
    {
        $heading = StatementEnvelope::htmlChargeHeading('Visit Date', 'Description', 'Amount');
        $detail = sprintf('%-10s  %-45s%8s', '01/01/2026', 'Office visit', '10.00');

        $this->assertSame(12, strpos($heading, 'Description'));
        $this->assertSame(12, strpos($detail, 'Office visit'));
        $this->assertSame(strlen($detail), strlen($heading));
    }

    /**
     * Carton measurements for a custom envelope, in inches.
     *
     * @return array{
     *     envelope_height: string,
     *     return_height: string,
     *     return_width: string,
     *     return_left: string,
     *     return_bottom: string,
     *     to_height: string,
     *     to_width: string,
     *     to_left: string,
     *     to_bottom: string
     * }
     */
    private static function defaultCarton(): array
    {
        return [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ];
    }


    public function testWindowedDetailKeepsAShortListWithTheFooter(): void
    {
        $out = StatementEnvelope::windowedDetail(
            "header\n",
            1,
            ["charge one\n", "charge two\n"],
            [1, 1],
            10,
            40,
            2,
            "FOOTER\n",
            "HEADING\n",
            'Continued',
            80
        );

        $this->assertStringNotContainsString("\014", $out);
        $this->assertStringNotContainsString('Continued', $out);
        $this->assertStringContainsString("charge one\n", $out);
        $this->assertStringContainsString("charge two\n", $out);
        $this->assertStringEndsWith("FOOTER\n", $out);
    }

    public function testWindowedDetailContinuesALongChargeList(): void
    {
        $lines = [];
        $rows = [];
        for ($i = 1; $i <= 30; ++$i) {
            $lines[] = 'charge ' . $i . "\n";
            $rows[] = 1;
        }
        $out = StatementEnvelope::windowedDetail(
            "header\n",
            5,
            $lines,
            $rows,
            8,
            12,
            2,
            "FOOTER\n",
            "HEADING\n",
            'Continued',
            80
        );

        $this->assertNotFalse(strpos($out, "\014"));
        $this->assertNotFalse(strpos($out, 'Continued'));
        $this->assertLessThan(strrpos($out, "FOOTER\n"), strpos($out, "\014"));
        $found = [];
        $cursor = 0;
        for ($i = 1; $i <= 30; ++$i) {
            $needle = 'charge ' . $i . "\n";
            $at = strpos($out, $needle, $cursor);
            $this->assertNotFalse($at);
            $found[] = $i;
            $cursor = $at + strlen($needle);
        }
        $this->assertSame(range(1, 30), $found);
        $this->assertStringEndsWith("FOOTER\n", $out);
    }

    public function testWindowedDetailSplitsADetailTallerThanASheet(): void
    {
        foreach ([[], ["charge\n"]] as $before) {
            $rows = [];
            for ($i = 1; $i <= 30; ++$i) {
                $rows[] = 'row ' . $i;
            }
            $out = StatementEnvelope::windowedDetail(
                "header\n",
                1,
                [...$before, implode("\n", $rows) . "\n"],
                [...array_fill(0, count($before), 1), 30],
                10,
                12,
                2,
                "FOOTER\n\n",
                'HEADING',
                'Continued',
                80
            );

            foreach (explode("\014", $out) as $sheet) {
                $this->assertLessThanOrEqual(12, substr_count($sheet, "\n"));
            }
            foreach ($rows as $row) {
                $this->assertStringContainsString($row . "\n", $out);
            }
            $this->assertStringEndsWith("FOOTER\n\n", $out);
        }
    }

    public function testAFirstDetailThatDoesNotFitKeepsTheContinuationMargin(): void
    {
        $out = StatementEnvelope::windowedDetail(
            "header\n",
            64,
            ["charge\nextra\n"],
            [2],
            64,
            65,
            2,
            "FOOTER\n",
            "HEADING\n",
            'Continued',
            80,
            '  ',
            3
        );

        $this->assertStringContainsString("\014\n\n\n  Continued", $out);
        $this->assertStringContainsString("  HEADING", $out);
    }

    public function testAChargeThatDoesNotFitTheFirstSheetStartsTheNext(): void
    {
        $out = StatementEnvelope::windowedDetail(
            "header\n",
            64,
            ["charge\nextra\n"],
            [2],
            64,
            65,
            2,
            "FOOTER\n",
            "HEADING\n",
            'Continued',
            80
        );

        $this->assertNotFalse(strpos($out, "\014"));
        $this->assertLessThan(strpos($out, "charge\n"), strpos($out, "\014"));
        $this->assertStringContainsString('Continued', $out);
    }

    public function testTheFooterUsesTheSuppliedPageBudget(): void
    {
        $out = StatementEnvelope::windowedDetail(
            "header\n",
            11,
            ["charge\n"],
            [1],
            12,
            12,
            2,
            "FOOTER\n",
            "HEADING\n",
            'Continued',
            80
        );

        $this->assertNotFalse(strpos($out, "\014"));
        $this->assertLessThan(strpos($out, "FOOTER\n"), strpos($out, "\014"));
    }

    public function testALongPatientMessageWrapsOntoTheNextLine(): void
    {
        $message = 'Please call the billing office about this balance before the end of the month so we can help.';
        $lines = StatementEnvelope::plainTextLines($message, 40);
        $this->assertGreaterThan(1, count($lines));
        $this->assertSame($message, implode(' ', $lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(40, mb_strlen($line, 'UTF-8'));
        }
        $city = str_repeat(' ', 38) . 'Fargo, ND 58102';
        $this->assertSame(
            [str_repeat(' ', 5) . 'Fargo, ND 58102'],
            StatementEnvelope::plainTextLines($city, 20),
        );
        $amount = str_repeat(' ', 38) . '12.50';
        $this->assertSame([str_repeat(' ', 15) . '12.50'], StatementEnvelope::plainTextLines($amount, 20));
        $wide = str_repeat('Please call ', 12) . '12.34';
        $wrapped = StatementEnvelope::plainTextLines($wide, 40);
        $this->assertGreaterThan(1, count($wrapped));
        foreach ($wrapped as $row) {
            $this->assertLessThanOrEqual(40, mb_strlen($row, 'UTF-8'));
        }
    }

    public function testAnIndentedRemitLineKeepsTheCity(): void
    {
        $line = str_repeat(' ', 38) . 'Fargo, ND 58102';
        $fitted = StatementEnvelope::fitPlainTextLine($line, 20);
        $this->assertSame(str_repeat(' ', 5) . 'Fargo, ND 58102', $fitted);
        $this->assertSame($line, StatementEnvelope::fitPlainTextLine($line, 80));
        $amount = str_repeat(' ', 38) . '12.50';
        $this->assertSame($amount, StatementEnvelope::fitPlainTextLine($amount, 20));
    }

    public function testAnAccentedNameKeepsTheIndentTheWindowAccepted(): void
    {
        $name = "Éléonore Geneviève de La Rivière";
        $line = str_repeat(' ', 51) . $name;
        $this->assertSame($line, StatementEnvelope::fitPlainTextLine($line, 51 + mb_strlen($name, 'UTF-8')));
    }


    public function testAWideAmountStaysInsideTheDetailRow(): void
    {
        $line = StatementEnvelope::textDetailLine('12/16/2026', 'Exam', '100000.00', 85);
        $this->assertSame(85, mb_strwidth($line, 'UTF-8'));
        $this->assertStringEndsWith('100000.00', $line);

        $ordinary = StatementEnvelope::textDetailLine('12/16/2026', 'Exam', '12.50', 85);
        $this->assertSame(85, mb_strwidth($ordinary, 'UTF-8'));
        $this->assertStringEndsWith('12.50', $ordinary);
    }

    public function testALongPaymentDescriptionWrapsInsteadOfBeingCut(): void
    {
        $description = 'Paid 12/16/2026: Patient Check Blue Cross Blue Shield of Somewhere Very Long';
        $line = StatementEnvelope::textDetailLine('12/16/2026', $description, '-12.50', 85);
        $rows = explode("\n", $line);
        $this->assertGreaterThan(1, count($rows));
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(85, mb_strwidth($row, 'UTF-8'));
        }
        $flat = str_replace([' ', "\n"], '', $line);
        $this->assertStringContainsString('SomewhereVeryLong', $flat);
        $this->assertStringContainsString('-12.50', $rows[0]);
    }

    public function testALongSeparatorTakesAnotherHeaderRow(): void
    {
        $line = str_repeat('_', 65);
        $this->assertCount(2, StatementEnvelope::plainTextLines($line, 58));
        $this->assertCount(1, StatementEnvelope::plainTextLines($line, 85));
    }

    public function testACharacterWiderThanTheWindowDoesNotFit(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '0.31',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '1',
            'to_width' => '0.31',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $this->assertNotNull($env->geometry());
        $this->assertFalse($env->recipientFits(['緯', '1', 'A']));
        $this->assertFalse($env->remitFits('緯', '1', 'A'));
    }

    public function testHtmlKeepsAShortAddressTheTextRowsReject(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '0.55',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $lines = ['Pat Example', '1 Main Street', 'Town ND 00000'];
        $this->assertNotNull($env->geometry());
        $this->assertFalse($env->recipientFits($lines));
        $this->assertTrue($env->htmlRecipientFits($lines));
        $this->assertTrue($env->htmlRemitFits('Clinic', '1 Main', 'Town ND 00000'));
    }

    public function testHtmlRejectsAnAddressThatWouldBeClipped(): void
    {
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, [
            'envelope_height' => '3-7/8',
            'return_height' => '1-3/16',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '0.55',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ]);
        $lines = [];
        for ($i = 0; $i < 12; $i++) {
            $lines[] = 'Address line ' . $i;
        }
        $this->assertFalse($env->htmlRecipientFits($lines));
    }

    /**
     * Put pdf_size back, including the global array when the key was absent.
     */
    private static function restorePdfSize(bool $had, mixed $previous): void
    {
        $bag = OEGlobalsBag::getInstance();
        if (!$had) {
            $bag->remove('pdf_size');
            return;
        }
        $bag->set('pdf_size', $previous);
    }

    public function testHugeFractionDenominatorDoesNotSaturateAtPhpIntMax(): void
    {
        $parsed = StatementEnvelope::parseInch('1/99999999999999999999');
        $this->assertNotNull($parsed);
        $this->assertGreaterThan(0.0, $parsed);
        $this->assertLessThan(1e-18, $parsed);
    }

    /**
     * A custom window height that validation accepts for rounding also holds
     * one line at the 8 pt floor in the HTML address preflight.
     */
    public function testAcceptedSmallestWindowHeightHoldsOneMinimumLine(): void
    {
        $custom = [
            'envelope_height' => '3-7/8',
            'return_height' => '0.26859',
            'return_width' => '3-1/2',
            'return_left' => '3/8',
            'return_bottom' => '2',
            'to_height' => '0.26859',
            'to_width' => '4',
            'to_left' => '3/8',
            'to_bottom' => '1/2',
        ];
        $env = new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom);
        $this->assertNotNull($env->geometry());
        $this->assertTrue($env->htmlRemitFits('Clinic', '', ''));
        $this->assertTrue($env->htmlRecipientFits(['Pat']));

        // Two minimum-size lines are taller than the window by more than the tolerance.
        $this->assertFalse($env->htmlRecipientFits(['Pat', 'Example']));

        $custom['return_width'] = '0.268591';
        $this->assertNotNull((new StatementEnvelope(StatementEnvelope::PROFILE_CUSTOM, $custom))->geometry());

        $stock = new StatementEnvelope(StatementEnvelope::PROFILE_HASH9);
        $this->assertTrue($stock->htmlRecipientFits(['Pat Example', '1 Main Street', 'Apt 2', 'Town ND 00000']));
    }
}
