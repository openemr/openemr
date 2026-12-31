/**
 * @jest-environment jsdom
 */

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
const $ = require('jquery');

const forms = path.resolve(__dirname, '../../interface/forms/eye_mag');
const store = fs.readFileSync(path.join(forms, 'js/impplan_store.js'), 'utf8');

const EXAM = '../../forms/eye_mag/save.php?sub=1&mode=update&id=17';

let answer;
let alerted;
let page;
let sent;

/**
 * Sends one of the page's requests and has the server answer it.
 */
function request(url, status, text = '{}') {
    answer = { status, text };
    $.ajax({ type: 'POST', url });
}

beforeAll(() => {
    alerted = jest.spyOn(window, 'alert').mockImplementation(() => {});
    $.ajaxTransport('+*', () => ({
        send: (headers, complete) => {
            const reply = ({ status, text }) => complete(status, '', { text });
            sent.push(reply);
            if (answer !== null) reply(answer);
        },
        abort: () => {},
    }));
    page = new Function('$', `${store}; return { store_IMPPLAN };`)($);
});

beforeEach(() => {
    sent = [];
    request(EXAM, 200);
    alerted.mockClear();
});

test('failed saves alert the user once', () => {
    request(EXAM, 404);
    request(EXAM, 404);

    expect(alerted).toHaveBeenCalledTimes(1);
    expect(alerted.mock.calls[0][0]).toContain('could not be saved');
});

test.each([
    ['the Impression/Plan', '../../forms/eye_mag/save.php?mode=update&store_IMPPLAN'],
    ['an issue', '../../forms/eye_mag/save.php?PMSFH_save=1&mode=update'],
    ['a drawing', '../../forms/eye_mag/save.php?id=17&canvas=RETINA'],
    ['the visit codes', '../../forms/eye_mag/save.php?mode=update&track=ThingOne'],
])('a failed save of %s alerts the user', (name, url) => {
    request(url, 404);

    expect(alerted).toHaveBeenCalledTimes(1);
});

test.each([
    ['a copy from a prior visit', '../../forms/eye_mag/save.php?copy=READONLY&skip_timeout_reset=1'],
    ['the preferences', '../../forms/eye_mag/save.php'],
    ['another page', '../../forms/eye_mag/view.php?display=PMSFH&id=17'],
])('a failed request for %s shows no alert', (name, url) => {
    request(url, 500);

    expect(alerted).not.toHaveBeenCalled();
});

test('a failure after a save that worked alerts again', () => {
    request(EXAM, 404);
    request(EXAM, 200);
    request(EXAM, 404);

    expect(alerted).toHaveBeenCalledTimes(2);
});

test('a save refused because another user holds the form does not allow a second alert', () => {
    request(EXAM, 404);
    request(EXAM, 200, 'Code 400');
    request(EXAM, 404);

    expect(alerted).toHaveBeenCalledTimes(1);
});

describe('an Impression/Plan save refused because another user holds the form', () => {
    const LOCKED = { status: 200, text: 'Code 400' };

    beforeEach(() => {
        document.body.innerHTML = '<input id="chart_status" value="on">';
        window.restoreSession = () => {};
        // The page's own code_400() makes the chart READ-ONLY and tells the user.
        window.code_400 = jest.fn(() => $('#chart_status').val('off'));
        sent = [];
        answer = null;
    });

    afterEach(() => {
        delete window.restoreSession;
        delete window.code_400;
        document.body.innerHTML = '';
    });

    test('makes the chart READ-ONLY once and does not send the queued list', () => {
        page.store_IMPPLAN([{ title: 'Cataract' }], '1');
        page.store_IMPPLAN([{ title: 'Glaucoma' }], '1');
        sent[0](LOCKED);

        expect(window.code_400).toHaveBeenCalledTimes(1);
        expect(sent).toHaveLength(1);
        expect(alerted).not.toHaveBeenCalled();
    });

    test('leaves a chart alone that is already READ-ONLY', () => {
        page.store_IMPPLAN([{ title: 'Cataract' }], '1');
        $('#chart_status').val('off');
        sent[0](LOCKED);

        expect(window.code_400).not.toHaveBeenCalled();
    });
});

test('the issue popup loads the script that shows the alert', () => {
    const popup = fs.readFileSync(path.join(forms, 'a_issue.php'), 'utf8');

    expect(popup).toContain('/js/impplan_store.js?');
});
