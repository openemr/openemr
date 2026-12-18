/**
 * @jest-environment jsdom
 *
 * Display order edits must notify the user settings form of the new value.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import $ from 'jquery';
import '../../public/js/multi-sorted-list-widget.js';

test('loading the display order widget leaves unrelated settings components uninitialized', () => {
    expect(window.oeUI.api).toBeUndefined();
    expect(window.oeUI.addressBookWidget).toBeUndefined();
});

test('editing display order notifies the Default handler on the submitted field', () => {
    document.body.innerHTML = `
        <div class="gbl-field-multi-sorted-list-widget">
            <template class="gbl-field-multi-sorted-list-item-template">
                <li class="gbl-field-multi-sorted-list-item">
                    <span class="text-label"></span>
                    <button class="btn-uparrow"></button>
                    <button class="btn-downarrow"></button>
                    <button class="btn-delete"></button>
                </li>
            </template>
            <select class="gbl-field-multi-sorted-list-picker">
                <option value=""></option>
                <option value="a">A</option>
                <option value="b">B</option>
            </select>
            <input type="hidden" id="form_1" class="gbl-field-multi-sorted-list-value">
            <ul class="gbl-field-multi-sorted-list-empty"></ul>
            <ul class="gbl-field-multi-sorted-list-container"></ul>
        </div>
        <input type="checkbox" id="toggle_1" checked>`;

    // edit_globals.php listens on the hidden form field, not the picker.
    const changes = [];
    $('#form_1').on('change', function () {
        $('#toggle_1').prop('checked', false);
        changes.push(this.value);
    });
    window.oeUI.multiSortedListWidget.init();
    expect($('#toggle_1').prop('checked')).toBe(true);

    const picker = document.querySelector('select');
    picker.value = 'a';
    picker.dispatchEvent(new Event('change'));
    expect($('#toggle_1').prop('checked')).toBe(false);

    // Selecting the last item again leaves the order unchanged.
    picker.value = 'a';
    picker.dispatchEvent(new Event('change'));
    expect(changes).toEqual(['a']);

    picker.value = 'b';
    picker.dispatchEvent(new Event('change'));
    document.querySelector('.btn-downarrow').click();
    document.querySelector('.btn-delete').click();
    expect(changes).toEqual(['a', 'a;b', 'b;a', 'a']);
});
