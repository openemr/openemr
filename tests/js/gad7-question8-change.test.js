/**
 * @jest-environment jsdom
 */

/**
 * On a reopened GAD-7 form, changing only question 8 must count as a change.
 * Close reads changes_made to decide whether to warn about unsaved answers.
 *
 * Run with: npm run test:js -- tests/js/gad7-question8-change.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const formScript = fs.readFileSync(
    path.resolve(__dirname, '../../interface/forms/gad7/gad7_javasrc.js'),
    'utf8'
);

// Load the form script as new.php and view.php do, with their globals, and show question 8.
function openFormWithSavedAnswer(savedAnswer) {
    document.body.innerHTML = '<form name="my_form"><p><span id="q8_place"></span></p></form>';
    const createQ8 = (question, menu) => {
        ['undef', '0', '1', '2', '3'].forEach((value, i) => {
            menu.options[i] = new Option(value, value);
        });
    };
    return new Function('xl', 'gad7_score', 'create_q8', 'savedAnswer', `${formScript}
        manage_question_8(savedAnswer);
        return { changesMade: () => changes_made, scores: () => all_scores };
    `)((text) => text, 6, createQ8, savedAnswer);
}

test('changing question 8 marks the form as changed and records the answer', () => {
    const form = openFormWithSavedAnswer('1');
    const menu = document.querySelector('select[name="difficulty"]');

    expect(menu.value).toBe('1');
    expect(form.changesMade()).toBe(false);

    menu.value = '3';
    menu.dispatchEvent(new Event('change'));

    expect(form.changesMade()).toBe(true);
    expect(form.scores()[7]).toBe(3);
});
