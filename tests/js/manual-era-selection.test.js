/**
 * @jest-environment jsdom
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
const fs = require('fs');
const path = require('path');
const hook = fs.readFileSync(path.join(__dirname, '../../public/js/manual-era-selection.js'), 'utf8');
const page = fs.readFileSync(path.join(__dirname, '../../interface/billing/sl_eob_process.php'), 'utf8');
const submitOnce = new Function(page.match(/function submitOnce\(form\) \{[\s\S]*?\n\}/)[0] + '; return submitOnce;')();

test.each([false, true])('native submit with initial cancellation %s', cancelFirst => {
    jest.useFakeTimers();
    try {
        document.body.innerHTML = '<form><input type="submit"><script data-event="openemr:billing:era:checks-selected" data-era="sample" data-digest="fixture"></script></form>';
        const form = document.querySelector('form');
        Object.defineProperty(document, 'currentScript', { configurable: true, value: form.querySelector('script') });
        new Function(hook)();
        form.onsubmit = () => submitOnce(form);
        const submit = () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        form.addEventListener('openemr:billing:era:checks-selected', e => {
            expect(e.detail).toEqual({ eraname: 'sample', archiveDigest: 'fixture' });
        });
        if (cancelFirst) {
            form.addEventListener('openemr:billing:era:checks-selected', e => e.preventDefault(), { once: true });
            expect(submit()).toBe(false);
            jest.runAllTimers();
            expect(form.dataset.submitted).toBeUndefined();
            expect(form.elements[0].disabled).toBe(false);
        }
        expect(submit()).toBe(true);
        expect(submit()).toBe(false);
        jest.runAllTimers();
        expect(form.elements[0].disabled).toBe(true);
    } finally {
        delete document.currentScript;
        jest.useRealTimers();
    }
});
