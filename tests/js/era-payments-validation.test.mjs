/**
 * @jest-environment jsdom
 */

/**
 * Regression tests for ERA upload form validation (#15789).
 *
 * Run with: npm run test:js -- tests/js/era-payments-validation.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { initEraPaymentsValidation } from '../../public/js/era_payments_validation.js';

function renderEraForm({ fileValue = '', hiddenCode = '', displayHtml = '' } = {}) {
    const validationMessages = JSON.stringify({
        chooseFile: 'Please Choose a file',
        selectInsurance: 'Select Insurance, by typing',
        takeInsurance: 'Take Insurance, from Drop Down',
    }).replace(/"/g, '&quot;');
    document.body.innerHTML = `
        <form id="era_payments_form"
              data-validation-messages="${validationMessages}">
            <input type="file" id="uploadedfile" />
            <input type="text" id="type_code" />
            <div id="div_insurance_or_patient">${displayHtml}</div>
            <input type="hidden" id="hidden_type_code" value="${hiddenCode}" />
            <button type="submit">Process ERA File</button>
        </form>
    `;

    const uploadedFile = document.getElementById('uploadedfile');
    if (fileValue !== '') {
        Object.defineProperty(uploadedFile, 'value', {
            value: fileValue,
            configurable: true,
        });
    }

    const alerts = [];
    const restoreSession = jest.fn();
    const fakeWin = {
        alert: (msg) => alerts.push(msg),
        top: { restoreSession },
    };

    initEraPaymentsValidation(document, fakeWin);

    const form = document.getElementById('era_payments_form');
    const submitEvent = new Event('submit', { bubbles: true, cancelable: true });
    form.dispatchEvent(submitEvent);

    return { submitEvent, alerts, restoreSession };
}

describe('ERA payments form validation (#15789)', () => {
    test('blocks submit and alerts when no ERA file is chosen', () => {
        const { submitEvent, alerts, restoreSession } = renderEraForm({
            fileValue: '',
            hiddenCode: '123',
            displayHtml: '123',
        });

        expect(submitEvent.defaultPrevented).toBe(true);
        expect(alerts).toEqual(['Please Choose a file']);
        expect(restoreSession).not.toHaveBeenCalled();
    });

    test('blocks submit and alerts when hidden_type_code is empty', () => {
        const { submitEvent, alerts, restoreSession } = renderEraForm({
            fileValue: 'C:\\fakepath\\test.835',
            hiddenCode: '',
            displayHtml: '',
        });

        expect(submitEvent.defaultPrevented).toBe(true);
        expect(alerts).toEqual(['Select Insurance, by typing']);
        expect(document.activeElement).toBe(document.getElementById('type_code'));
        expect(restoreSession).not.toHaveBeenCalled();
    });

    test('blocks submit and alerts when displayed insurance ID does not match hidden_type_code', () => {
        const { submitEvent, alerts, restoreSession } = renderEraForm({
            fileValue: 'C:\\fakepath\\test.835',
            hiddenCode: '123',
            displayHtml: '456',
        });

        expect(submitEvent.defaultPrevented).toBe(true);
        expect(alerts).toEqual(['Take Insurance, from Drop Down']);
        expect(document.activeElement).toBe(document.getElementById('type_code'));
        expect(restoreSession).not.toHaveBeenCalled();
    });

    test('allows submit when insurer ID matches without surrounding whitespace', () => {
        const { submitEvent, alerts, restoreSession } = renderEraForm({
            fileValue: 'C:\\fakepath\\test.835',
            hiddenCode: '123',
            displayHtml: '123',
        });

        expect(submitEvent.defaultPrevented).toBe(false);
        expect(alerts).toEqual([]);
        expect(restoreSession).toHaveBeenCalledTimes(1);
    });

    test('allows submit after POST reload when div_insurance_or_patient has surrounding whitespace', () => {
        const { submitEvent, alerts, restoreSession } = renderEraForm({
            fileValue: 'C:\\fakepath\\test.835',
            hiddenCode: '123',
            displayHtml: '\n                                        123\n                                    ',
        });

        expect(submitEvent.defaultPrevented).toBe(false);
        expect(alerts).toEqual([]);
        expect(restoreSession).toHaveBeenCalledTimes(1);
    });
});
