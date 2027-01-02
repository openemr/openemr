/**
 * @jest-environment jsdom
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* global __dirname */

const fs = require('fs');
const path = require('path');

const template = fs.readFileSync(
    path.resolve(__dirname, '../../templates/prescription/general_list.html.twig'),
    'utf8'
);

beforeEach(async () => {
    document.body.innerHTML = `
        <form name="presc">
            <input type="checkbox" class="check_list" name="check_list" value="10" checked>
            <input type="checkbox" class="check_list" name="check_list" value="20">
        </form>
        <a id="multiprintSendEmail" href="#"></a>
        <div id="sendEmailSection" class="d-none"></div>
        <form id="sendPrescriptionForm">
            <input type="hidden" name="sendEmailPrescriptionIds" id="sendEmailPrescriptionIds">
            <input type="checkbox" name="useDefaultMailClient">
        </form>
    `;

    const $ = require('jquery');
    window.$ = window.jQuery = $;
    window.top.restoreSession = jest.fn(() => true);
    window.fetch = jest.fn(() => new Promise(() => {}));
    document.presc = document.querySelector('form[name="presc"]');
    document.presc.check_list = document.querySelectorAll('.check_list');
    const form = document.getElementById('sendPrescriptionForm');
    form.sendEmailPrescriptionIds = document.getElementById('sendEmailPrescriptionIds');
    form.useDefaultMailClient = form.elements.useDefaultMailClient;

    const scripts = [...template.matchAll(/<script>([\s\S]*?)<\/script>/g)];
    const source = [scripts[0][1], scripts[scripts.length - 1][1]].join('\n')
        .replace(/{% if printPrescriptionId %}[\s\S]*?{% endif %}/g, '')
        .replace(/{#[\s\S]*?#}/g, '')
        .replace(/{%[\s\S]*?%}/g, '')
        .replace(/{{[\s\S]*?}}/g, 'TOKEN');
    window.TOKEN = '';
    window.eval(source);
    await new Promise(resolve => $(resolve));
});

test('restored selections are synchronized at load and when opening email', () => {
    const ids = document.getElementById('sendEmailPrescriptionIds');
    expect(ids.value).toBe(':10:');
    ids.value = '';

    window.$('#multiprintSendEmail').trigger('click');

    expect(ids.value).toBe(':10:');
    expect(document.getElementById('sendEmailSection').classList.contains('d-none')).toBe(false);
});

test.each([false, true])('submission refreshes selected IDs (default mail client: %s)', useMailClient => {
    const form = document.getElementById('sendPrescriptionForm');
    form.useDefaultMailClient.checked = useMailClient;
    document.querySelectorAll('.check_list')[0].checked = false;
    document.querySelectorAll('.check_list')[1].checked = true;
    form.sendEmailPrescriptionIds.value = ':10:';

    window.$(form).triggerHandler('submit');

    expect(form.sendEmailPrescriptionIds.value).toBe(':20:');
    if (useMailClient) {
        expect(window.fetch).toHaveBeenCalledWith(expect.stringContaining('ids=:20:'));
    }
});
