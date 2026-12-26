/**
 * @jest-environment jsdom
 */

/**
 * PHQ-9 severity label shown while the form is being filled in.
 *
 * Run with: npm run test:js -- tests/js/phq9-severity.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const read = (file) => fs.readFileSync(path.resolve(__dirname, '../..', file), 'utf8');
const severitySource = read('public/js/phq9_severity.js');
const formSource = read('interface/forms/phq9/phq9_javasrc.js');

describe('PHQ-9 severity label', () => {
    beforeEach(() => {
        window.xl = (text) => text;
        window.phq9_score = 0;
        window.create_q10 = () => {};
        document.body.innerHTML = '<form name="my_form"><table><tr><td><span id="show_phq9_score"></span></td></tr></table></form>';
        window.eval(severitySource);
        window.eval(formSource);
    });

    test.each([
        [0, 'No depressive disorder'],
        [1, 'Minimal depressive disorder'],
        [4, 'Minimal depressive disorder'],
        [5, 'Mild depressive disorder'],
        [9, 'Mild depressive disorder'],
        [10, 'Moderate depressive disorder'],
        [14, 'Moderate depressive disorder'],
        [15, 'Moderately severe depressive disorder'],
        [19, 'Moderately severe depressive disorder'],
        [20, 'Severe depressive disorder'],
        [27, 'Severe depressive disorder']
    ])('total %i is "%s"', (total, label) => {
        expect(window.phq9SeverityLabel(total)).toBe(label);
        expect(window.phq9SeverityLabel(String(total))).toBe(label);
    });

    test('the form shows the label and updates it with each answer', () => {
        // The form keeps "select" boxes for question 10; stub them out, they do not affect the label.
        window.manage_question_10 = () => {};
        window.update_score(0, '3');
        window.update_score(1, '3');
        window.update_score(2, '1');
        expect(document.querySelector('td b').innerText ?? document.querySelector('td b').textContent)
            .toMatch(/^7 - +Mild depressive disorder$/);
        window.update_score(3, '3');
        expect(document.querySelector('td b').innerText).toMatch(/^10 - +Moderate depressive disorder$/);
    });

    test('question 10 is updated even when the label script did not load', () => {
        window.phq9SeverityLabel = undefined;
        window.manage_question_10 = jest.fn();
        expect(() => window.update_score(0, '1')).toThrow();
        expect(window.manage_question_10).toHaveBeenCalledWith('undef');
    });
});
