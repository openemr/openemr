/**
 * @jest-environment jsdom
 */

/**
 * Tests that the appointment dialog's form carries the session's CSRF token once the page loads.
 *
 * Run with: npm run test:js -- tests/js/add-edit-event-csrf-token.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/calendar/add_edit_event.js'),
    'utf8'
);

test('the form posts the CSRF token the page gave the script', () => {
    document.body.innerHTML = '<form><input type="hidden" name="form_action" value="save" /></form>';
    window.addEditEventConfig = {csrfToken: 'page-token'};
    new Function(src)();
    document.dispatchEvent(new Event('DOMContentLoaded'));

    expect(new FormData(document.forms[0]).getAll('csrf_token_form')).toEqual(['page-token']);
});
