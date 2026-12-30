/**
 * @jest-environment jsdom
 */

/**
 * Clinical decision rules admin: edit forms and delete links send the form token.
 *
 * Run with: npm run test:js -- tests/js/rules-admin-form-token.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const scriptDir = path.resolve(__dirname, '../../interface/super/rules/www/js');
const editSource = fs.readFileSync(path.join(scriptDir, 'edit.js'), 'utf8');
const detailSource = fs.readFileSync(path.join(scriptDir, 'detail.js'), 'utf8');

const TOKEN = 'token-from-main-window';

let submitted;

beforeEach(() => {
    jest.resetModules();
    const jQuery = require('jquery');
    window.jQuery = jQuery;
    window.$ = jQuery;
    // Under jsdom, top === window, so this stands in for the main window's token.
    window.csrf_token_js = TOKEN;
    window.restoreSession = () => true;
    submitted = [];
    jest.spyOn(window.HTMLFormElement.prototype, 'submit').mockImplementation(function () {
        submitted.push(this);
    });
});

afterEach(() => {
    jest.restoreAllMocks();
    document.body.innerHTML = '';
});

function ready() {
    return new Promise((resolve) => {
        window.$(resolve);
    });
}

function tokenFields(form) {
    return Array.from(form.querySelectorAll('input[name="csrf_token_form"]'));
}

describe('edit.js', () => {
    beforeEach(async () => {
        document.body.innerHTML = `
            <a href="javascript:;" id="btn_save">Save</a>
            <form action="index.php?action=edit!submit_summary" method="post" id="frm_submit">
                <input type="hidden" name="id" value="rule_1" />
            </form>`;
        window.eval(editSource);
        window.rule_edit({}).init();
        await ready();
    });

    test('save adds the token to the form', () => {
        window.$('#btn_save').trigger('click');

        const form = document.getElementById('frm_submit');
        expect(submitted).toEqual([form]);
        expect(tokenFields(form).map((field) => field.value)).toEqual([TOKEN]);
    });

    test('a second save does not add a second token', () => {
        window.$('#btn_save').trigger('click');
        window.$('#btn_save').trigger('click');

        expect(tokenFields(document.getElementById('frm_submit'))).toHaveLength(1);
    });
});

describe('detail.js', () => {
    const deleteUrl = 'index.php?action=edit!delete_filter&id=rule_1&guid=abc';

    beforeEach(async () => {
        document.body.innerHTML = `
            <a href="index.php?action=edit!filter&id=rule_1&guid=abc" class="action_link" id="edit">(edit)</a>
            <a href="${deleteUrl}" class="action_link post_link" id="delete">(delete)</a>`;
        window.eval(detailSource);
        window.rule_detail({editable: true}).init();
        await ready();
    });

    test('a delete link posts to its URL with the token', () => {
        const link = document.getElementById('delete');
        const click = new MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(click);

        expect(click.defaultPrevented).toBe(true);
        expect(submitted).toHaveLength(1);
        const form = submitted[0];
        expect(form.method).toBe('post');
        expect(form.action).toBe(link.href);
        expect(tokenFields(form).map((field) => field.value)).toEqual([TOKEN]);
    });

    test('an edit link still navigates', () => {
        const click = new MouseEvent('click', {bubbles: true, cancelable: true});
        document.getElementById('edit').dispatchEvent(click);

        expect(click.defaultPrevented).toBe(false);
        expect(submitted).toHaveLength(0);
    });
});
