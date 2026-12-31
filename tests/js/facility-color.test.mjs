/**
 * Tests the facility form's color picker and text box.
 *
 * Run with: npm run test:js -- tests/js/facility-color.test.mjs
 *
 * @jest-environment jsdom
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { syncFacilityColor } from '../../public/js/facility-color.js';

describe('facility color', () => {
    let text;
    let picker;

    beforeEach(() => {
        document.body.innerHTML = '<input type="text" id="ncolor"><input type="color" id="ncolor_picker" value="#ffffff">';
        text = document.getElementById('ncolor');
        picker = document.getElementById('ncolor_picker');
        syncFacilityColor(document);
    });

    test('the text box stays blank until the user picks a color', () => {
        expect(text.value).toBe('');
    });

    test('a picked color fills the text box', () => {
        picker.value = '#00ff88';
        picker.dispatchEvent(new Event('input'));
        expect(text.value).toBe('#00ff88');
    });

    test('accepting the color already shown fills the text box', () => {
        picker.dispatchEvent(new Event('change'));
        expect(text.value).toBe('#ffffff');
    });

    test('a typed color updates the picker', () => {
        text.value = '#ABCDEF';
        text.dispatchEvent(new Event('change'));
        expect(picker.value).toBe('#abcdef');
    });

    test('a typed short color updates the picker and stays as typed', () => {
        text.value = '#aBc';
        text.dispatchEvent(new Event('change'));
        expect(picker.value).toBe('#aabbcc');
        expect(text.value).toBe('#aBc');
    });

    test('a saved short color shows in the picker when the form opens', () => {
        document.body.innerHTML = '<input type="text" id="ncolor" value="#0f8"><input type="color" id="ncolor_picker" value="#0f8">';
        syncFacilityColor(document);
        expect(document.getElementById('ncolor_picker').value).toBe('#00ff88');
        expect(document.getElementById('ncolor').value).toBe('#0f8');
    });

    test('the picker stays white when no color is saved', () => {
        expect(picker.value).toBe('#ffffff');
    });
});
