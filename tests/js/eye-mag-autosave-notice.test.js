/**
 * The eye exam page saves in the background. It alerts the user when a save fails, once until a
 * later save works.
 *
 * Run with: npm run test:js -- tests/js/eye-mag-autosave-notice.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const scripts = path.resolve(__dirname, '../../interface/forms/eye_mag/js');
const store = fs.readFileSync(path.join(scripts, 'impplan_store.js'), 'utf8');
const submitForm = fs.readFileSync(path.join(scripts, 'eye_base.php'), 'utf8')
    .match(/function submit_form\(action\) \{[\s\S]*?\n\};/)[0];

/**
 * Loads the page's own submit_form(), whose saves settle when settle(worked) is called.
 */
function loadPage() {
    const page = { alert: jest.fn(), populated: jest.fn(), lockedOut: jest.fn(), addEventListener: () => {} };
    let request;
    const $ = () => ({ val: () => '17', serialize: () => 'form_id=17' });
    $.ajax = () => {
        request = { done: [], fail: [] };
        const chain = {
            done: (callback) => { request.done.push(callback); return chain; },
            fail: (callback) => { request.fail.push(callback); return chain; },
        };
        return chain;
    };
    const build = new Function(
        '$', 'window', 'top', 'populate_form', 'code_400', 'formData',
        `${store}\n${submitForm}\nreturn submit_form;`
    );
    const submit = build($, page, { restoreSession: () => {} }, page.populated, page.lockedOut, '');
    page.save = (worked, result = '{}') => {
        submit('0');
        request[worked ? 'done' : 'fail'].forEach((callback) => callback(result));
    };
    return page;
}

test('a failed save alerts the user once', () => {
    const page = loadPage();

    page.save(false);
    page.save(false);

    expect(page.alert).toHaveBeenCalledTimes(1);
    expect(page.alert.mock.calls[0][0]).toContain('could not be saved');
});

test('a save that works shows no alert and still fills the form', () => {
    const page = loadPage();

    page.save(true);

    expect(page.alert).not.toHaveBeenCalled();
    expect(page.populated).toHaveBeenCalledWith('{}');
});

test('a failure after a save that worked alerts again', () => {
    const page = loadPage();

    page.save(false);
    page.save(true);
    page.save(false);

    expect(page.alert).toHaveBeenCalledTimes(2);
});

test('a save refused because another user holds the form does not allow a second alert', () => {
    const page = loadPage();

    page.save(false);
    page.save(true, 'Code 400');
    page.save(false);

    expect(page.lockedOut).toHaveBeenCalledTimes(1);
    expect(page.alert).toHaveBeenCalledTimes(1);
});
