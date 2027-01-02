/**
 * The highlighted row of the live patient search (interface/themes/core/patient-lookup.scss):
 * its words must reach 4.5:1 against the row, and against the matched text, in each theme.
 *
 * Run with: npm run test:js -- tests/js/patient-lookup-contrast.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { fileURLToPath } from 'node:url';
import * as sass from 'sass';

const themeCore = fileURLToPath(new URL('../../interface/themes/core', import.meta.url));

/** A color in a compiled rule as [r, g, b], each 0 to 255. */
function color(css, selector, property) {
    const rule = css.split('}').find((part) => part.split('{')[0].trim() === selector) ?? '';
    const value = rule.match(new RegExp('(?:^|[;{\\s])' + property + ':\\s*([^;]+)'))?.[1].trim() ?? '';
    const hex = value.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i)?.[1];
    if (hex) {
        const digits = hex.length === 3 ? [...hex].map((digit) => digit + digit) : hex.match(/../g);
        return digits.map((pair) => Number.parseInt(pair, 16));
    }
    const channels = value.match(/^rgb\(([^)]+)\)$/)?.[1].split(/[,\s]+/)
        .map((channel) => (channel.endsWith('%') ? Number.parseFloat(channel) * 2.55 : Number(channel)));
    if (channels?.length !== 3) {
        throw new Error(`No ${property} color in ${selector}: "${value}"`);
    }
    return channels;
}

function luminance(rgb) {
    const [r, g, b] = rgb.map((channel) => channel / 255)
        .map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(a, b) {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (light + 0.05) / (dark + 0.05);
}

// $primary, $white and $black as each theme sets them; Dark and Solar swap the last two.
test.each([
    ['light', '#007bff', '#ffffff', '#111827'],
    ['manila', '#007bff', '#fff', '#000'],
    ['dark', '#007bff', '#000', '#fff'],
    ['solar', '#b58900', '#000', '#fff'],
    ['cobalt blue', '#38619b', '#fff', '#000'],
    ['forest green', '#2f5d01', '#fff', '#000'],
])('the highlighted row can be read in the %s theme', (name, primary, white, black) => {
    const { css } = sass.compileString(`
        $primary: ${primary}; $white: ${white}; $black: ${black}; $warning: #ffc107;
        $gray-200: #e9ecef; $gray-600: #868e96; $gray-800: #343a40; $gray-900: #212529;
        $box-shadow: none; $zindex-dropdown: 1000;
        @import "patient-lookup";
    `, { loadPaths: [themeCore], silenceDeprecations: ['import'] });
    const row = '.patient-lookup-option.active';
    const words = color(css, row, 'color');

    expect(contrast(words, color(css, row, 'background-color'))).toBeGreaterThanOrEqual(4.5);
    expect(contrast(words, color(css, row + ' .patient-lookup-match', 'background-color'))).toBeGreaterThanOrEqual(4.5);
    // Faded words would fall below what is measured here.
    expect(css.slice(css.indexOf(row), css.indexOf('.patient-lookup-note'))).not.toContain('opacity');
});
