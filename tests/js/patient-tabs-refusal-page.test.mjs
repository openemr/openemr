/**
 * @jest-environment jsdom
 */

/**
 * The pages sent instead of a refused patient tab page
 * (public/js/patient-tabs/refusal-page.js).
 *
 * Run with: npm run test:js -- tests/js/patient-tabs-refusal-page.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { shouldStepBack, startRefusalPage } from '../../public/js/patient-tabs/refusal-page.js';

describe('shouldStepBack', () => {
    const origin = 'https://emr.example';
    test.each([
        ['a page in the same frame linked here', origin + '/interface/patient_file/summary/demographics.php', 3, true],
        ['the main window opened the frame', origin + '/interface/main/tabs/main.php', 3, false],
        ['another site linked here', 'https://other.example/x', 3, false],
        ['no referrer', '', 3, false],
        ['nothing to go back to', origin + '/interface/patient_file/summary/demographics.php', 1, false],
    ])('%s', (_case, referrer, historyLength, expected) => {
        expect(shouldStepBack({ referrer, origin, historyLength })).toBe(expected);
    });
});

describe('startRefusalPage', () => {
    afterEach(() => {
        delete window.oeWindowNotInUse;
        delete window.showPatientLimit;
        delete window.notePatientTabRefusal;
        document.body.innerHTML = '';
        delete document.body.dataset.patientTabRefusal;
        delete document.body.dataset.patientTab;
    });

    test('a not-saved page marks its patient tab in the main window', () => {
        window.notePatientTabRefusal = jest.fn();
        document.body.dataset.patientTabRefusal = 'not-saved';
        document.body.dataset.patientTab = 'tab1';
        startRefusalPage(window);
        expect(window.notePatientTabRefusal).toHaveBeenCalledWith('tab1');
    });

    test('a page refused because the window is no longer in use locks the window', () => {
        window.oeWindowNotInUse = jest.fn();
        document.body.dataset.patientTabRefusal = 'window';
        startRefusalPage(window);
        expect(window.oeWindowNotInUse).toHaveBeenCalledWith(true);
    });

    test('a limit page shows the limit dialog in the main window', () => {
        window.showPatientLimit = jest.fn();
        document.body.dataset.patientTabRefusal = 'limit';
        startRefusalPage(window);
        expect(window.showPatientLimit).toHaveBeenCalledTimes(1);
    });

    test('Go Back steps back', () => {
        const back = jest.spyOn(window.history, 'back').mockImplementation(() => {});
        document.body.dataset.patientTabRefusal = 'not-saved';
        document.body.innerHTML = '<button type="button" data-patient-tab-back>Go Back</button>';
        startRefusalPage(window);
        document.querySelector('[data-patient-tab-back]').click();
        expect(back).toHaveBeenCalledTimes(1);
        back.mockRestore();
    });

    test('a page outside the main window does nothing', () => {
        document.body.dataset.patientTabRefusal = 'not-saved';
        expect(() => startRefusalPage(window)).not.toThrow();
    });
});
