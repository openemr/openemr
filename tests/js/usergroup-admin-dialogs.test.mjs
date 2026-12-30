/**
 * @jest-environment jsdom
 */

/**
 * Tests for the User / Groups page's dialog links.
 *
 * Run with: npm run test:js -- tests/js/usergroup-admin-dialogs.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { initUsergroupAdminDialogs } from '../../public/js/usergroup_admin_dialogs.js';

function click(element) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    element.dispatchEvent(event);
    return event;
}

describe('User / Groups dialog links', () => {
    let doc;
    let win;

    beforeEach(() => {
        // A fresh document per test, so listeners from one test never see another's clicks.
        doc = document.implementation.createHTMLDocument('User / Groups');
        win = { dlgopen: jest.fn() };
        initUsergroupAdminDialogs(doc, win);
    });

    test('opens a user link added after the script ran, as rows streaming in are', () => {
        doc.body.innerHTML = '<a href="user_admin.php?id=7" class="medium_modal"><b>alice</b></a>';

        const event = click(doc.querySelector('b'));

        expect(event.defaultPrevented).toBe(true);
        expect(win.dlgopen).toHaveBeenCalledTimes(1);
        expect(win.dlgopen).toHaveBeenCalledWith('', '', 'modal-mlg', 450, '', '', {
            type: 'iframe',
            url: 'user_admin.php?id=7',
        });
    });

    test('opens the Add User button in a dialog', () => {
        doc.body.innerHTML = '<a href="usergroup_admin_add.php" class="medium_modal btn">Add User</a>';

        click(doc.querySelector('a'));

        expect(win.dlgopen).toHaveBeenCalledWith('', '', 'modal-mlg', 450, '', '', {
            type: 'iframe',
            url: 'usergroup_admin_add.php',
        });
    });

    test('leaves other links alone', () => {
        doc.body.innerHTML = '<a href="facility_user.php">Facility</a>';

        const event = click(doc.querySelector('a'));

        expect(event.defaultPrevented).toBe(false);
        expect(win.dlgopen).not.toHaveBeenCalled();
    });
});
