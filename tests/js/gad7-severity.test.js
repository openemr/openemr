/**
 * @jest-environment jsdom
 */

/**
 * The GAD-7 form shows the running total and its severity while it is filled
 * in, and again when a saved form is reopened.
 *
 * Run with: npm run test:js -- tests/js/gad7-severity.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    jmanuellb <jmanuellb@users.noreply.github.com>
 * @copyright Copyright (c) 2026 jmanuellb
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const formDir = path.resolve(__dirname, '../../interface/forms/gad7');
const formScript = fs.readFileSync(path.join(formDir, 'gad7_javasrc.js'), 'utf8');
const viewSource = fs.readFileSync(path.join(formDir, 'view.php'), 'utf8');

const questions = [
    'nervous_score',
    'control_worry_score',
    'worry_score',
    'relax_score',
    'restless_score',
    'irritable_score',
    'fear_score',
];

const cases = [
    [0, 'No anxiety disorder'],
    [4, 'No anxiety disorder'],
    [5, 'Mild anxiety disorder'],
    [9, 'Mild anxiety disorder'],
    [10, 'Moderate anxiety disorder'],
    [14, 'Moderate anxiety disorder'],
    [15, 'Severe anxiety disorder'],
    [21, 'Severe anxiety disorder'],
];

// Spread a total over the seven questions, at most 3 points each.
function answersFor(total) {
    return questions.map((_, i) => Math.min(3, Math.max(0, total - i * 3)));
}

function buildForm() {
    const selects = questions.map((name) => `<select name="${name}">
        <option value="0"></option><option value="1"></option>
        <option value="2"></option><option value="3"></option></select>`);
    document.body.innerHTML = `<form name="my_form">${selects.join('')}</form>
        <p><span id="q8_place"></span></p><p><span id="show_gad7_score"></span></p>`;
    // Browsers let scripts reach fields as document.my_form.<name>; jsdom does not.
    document.my_form = document.forms.my_form.elements;
}

// The page and gad7_javasrc.js share globals, so both run in one function scope.
function run(pageScript) {
    new Function('xl', 'document', `
        var gad7_score = 0;
        function create_q8(question, menu) {
            for (var n = 0; n < 5; n++) { menu.options[n] = new Option('', String(n - 1)); }
        }
        ${formScript}
        ${pageScript}`)((text) => text, document);
    // jsdom does not link innerText to the text nodes, and the form uses both.
    const total = document.querySelector('b');
    return (total.innerText ?? total.textContent).replace(/\s+/g, ' ');
}

// The scripts view.php prints after each question, with the stored answers
// filled in the way js_escape() prints a varchar column: as a quoted string.
function reopenScript(answers) {
    const stored = { difficulty: '0' };
    questions.forEach((name, i) => {
        stored[name] = String(answers[i]);
    });
    const scripts = Array.from(viewSource.matchAll(/<script>([\s\S]*?)<\/script>/gi), (match) => match[1])
        .filter((script) => /\$obj\[/.test(script));
    expect(scripts).toHaveLength(questions.length + 1);
    return scripts.join('\n').replace(
        /<\?php echo js_escape\(\$obj\[['"](\w+)['"]\]\);\s*\?>/g,
        (_, name) => JSON.stringify(stored[name])
    );
}

describe('GAD-7 severity', () => {
    beforeEach(buildForm);

    test.each(cases)('new form with a total of %i shows "%s"', (total, label) => {
        const answers = answersFor(total);
        const script = answers.map((answer, i) => `update_score(${i}, "${answer}");`).join('\n');

        expect(run(script)).toBe(`${total} - ${label}`);
    });

    test.each(cases)('reopened form with a total of %i shows "%s"', (total, label) => {
        expect(run(reopenScript(answersFor(total)))).toBe(`${total} - ${label}`);
    });

    test('changing an answer in a reopened form updates the total', () => {
        const script = reopenScript([1, 1, 1, 1, 1, 1, 1]) + '\nupdate_score(0, "3");';

        expect(run(script)).toBe('9 - Mild anxiety disorder');
    });
});
