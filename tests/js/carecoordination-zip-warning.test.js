/**
 * @jest-environment jsdom
 *
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const template = fs.readFileSync(path.resolve(
    __dirname,
    '../../interface/modules/zend_modules/module/Carecoordination/view/carecoordination/carecoordination/upload.phtml'
), 'utf8');
const source = template.slice(
    template.indexOf('    async function handleFileUpload('),
    template.indexOf('    function getCCDAComponents(')
).replace(/<\?php echo xlj\([\s\S]*?\); \?>/g, '"Upload failed"')
    .replace(/<\?php[\s\S]*?\?>/g, '');

async function upload(payloads) {
    document.body.innerHTML = '<form id="form_ccda_import"></form>';
    const submit = jest.fn();
    const jquery = {
        animate() { return this; },
        get() { return { scrollHeight: 1 }; },
        show() { return this; },
        submit,
    };
    const fetch = jest.fn().mockImplementation(async () => {
        const page = document.implementation.createHTMLDocument();
        const input = page.createElement('input');
        input.id = 'zip-omission-payload';
        input.setAttribute('value', JSON.stringify(payloads[fetch.mock.calls.length - 1]));
        page.body.appendChild(input);
        return { ok: true, text: async () => page.documentElement.outerHTML };
    });
    const makeStatus = function () {
        this.setFileNameSize = () => {};
        this.setProgress = () => {};
    };
    const handleFileUpload = new Function(
        'document', 'DOMParser', 'FormData', 'createStatusbar', '$', 'alert', 'fetch',
        source + '\nreturn handleFileUpload;'
    )(document, DOMParser, class { append() {} }, makeStatus, () => jquery, jest.fn(), fetch);
    await handleFileUpload(payloads.map((_, i) => ({ name: `archive-${i}.zip`, size: 2 })), jquery);
    expect(submit).toHaveBeenCalledTimes(1);
    return document.querySelector('[name="zip_omissions"]');
}

test('carries omitted archive paths through the final form submission', async () => {
    const input = await upload([[], ['import/person/ccda.xml']]);
    expect(JSON.parse(input.value)).toEqual(['archive-1.zip: import/person/ccda.xml']);
});

test('does not send an omission warning for within-limit uploads', async () => {
    expect(await upload([[]])).toBeNull();
});
