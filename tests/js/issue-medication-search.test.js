/**
 * @jest-environment jsdom
 */

/**
 * Tests for the medication search ranking of the issue form (library/js/issue_medication_search.js).
 *
 * Run with: npm run test:js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const search = require('../../library/js/issue_medication_search.js');

const row = (code, description, codetype = 'RXCUI') =>
    ({DT_RowId: 'CID|' + JSON.stringify({code, description, codetype})});
const descriptions = (items) => items.map((i) => i.description);

describe('parseResult', () => {
    test('reads code, code type and description', () => {
        expect(search.parseResult(row('1191', 'Aspirin'))).toEqual(
            {code: '1191', codeType: 'RXCUI', description: 'Aspirin'}
        );
    });

    test('keeps only the part of the code before a pipe', () => {
        expect(search.parseResult(row('1191|extra', 'Aspirin')).code).toBe('1191');
    });

    test.each([
        ['no row', null],
        ['no DT_RowId', {}],
        ['wrong prefix', {DT_RowId: 'XID|{}'}],
        ['an array payload', {DT_RowId: 'CID|[]'}],
        ['a missing code', row('', 'Aspirin')],
        ['a missing description', row('1191', '')],
        ['a missing code type', row('1191', 'Aspirin', '')],
    ])('%s gives null', (name, input) => {
        expect(search.parseResult(input)).toBeNull();
    });

    test('a null description counts as missing, not as the text "null"', () => {
        expect(search.parseResult({DT_RowId: 'CID|' + JSON.stringify({code: '1191', description: null, codetype: 'RXCUI'})})).toBeNull();
    });

    test('invalid JSON gives null and is logged', () => {
        const log = jest.spyOn(console, 'error').mockImplementation(() => {});
        expect(search.parseResult({DT_RowId: 'CID|{not json'})).toBeNull();
        expect(log).toHaveBeenCalled();
        log.mockRestore();
    });
});

describe('scoreResult', () => {
    const score = (description, term) => search.scoreResult({description}, term);

    test('exact > starts with > bracket start > word start > contains > none', () => {
        const scores = [
            score('aspirin', 'aspirin'),
            score('aspirin 81 mg', 'aspirin'),
            score('acetaminophen [aspirin]', 'aspirin'),
            score('buffered aspirin', 'aspirin'),
            score('nonaspirin', 'aspirin'),
            score('ibuprofen', 'aspirin'),
        ];
        expect(scores).toEqual([1000, 950, 925, 900, 500, 0]);
    });

    test('ignores case and surrounding blanks of the term', () => {
        expect(score('Aspirin', '  ASPIRIN ')).toBe(1000);
    });

    test('an empty term scores 0', () => {
        expect(score('Aspirin', '   ')).toBe(0);
    });

    test('regular expression characters in the term are matched literally', () => {
        expect(score('vitamin b (12)', '(12')).toBe(900);
        expect(score('vitamin b12', 'b.2')).toBe(0);
    });
});

describe('rankResults', () => {
    test('puts the exact match first even when it comes late in the rows', () => {
        const rows = [
            row('1', 'Acetaminophen / aspirin / caffeine'),
            row('2', 'Aspirin 81 MG'),
            row('3', 'Buffered Aspirin'),
            row('4', 'Aspirin'),
        ];
        expect(descriptions(search.rankResults(rows, 'aspirin', 25))).toEqual([
            'Aspirin',
            'Aspirin 81 MG',
            'Acetaminophen / aspirin / caffeine',
            'Buffered Aspirin',
        ]);
    });

    test('equal scores are ordered by description', () => {
        const rows = [row('1', 'Aspirin 325 MG'), row('2', 'Aspirin 100 MG')];
        expect(descriptions(search.rankResults(rows, 'aspirin', 25))).toEqual(['Aspirin 100 MG', 'Aspirin 325 MG']);
    });

    test('drops duplicates of the same code type and code, keeps other code types', () => {
        const rows = [
            row('1191', 'Aspirin'),
            row('1191', 'Aspirin'),
            row('1191', 'Aspirin', 'RXNORM'),
        ];
        expect(search.rankResults(rows, 'aspirin', 25)).toHaveLength(2);
    });

    test('skips unreadable rows and keeps only the best `limit`', () => {
        const rows = [{}, row('1', 'Aspirin'), row('2', 'Aspirin 81'), row('3', 'Aspirin 325')];
        const ranked = search.rankResults(rows, 'aspirin', 2);
        expect(descriptions(ranked)).toEqual(['Aspirin', 'Aspirin 325']);
    });
});

describe('code selection rules', () => {
    const all = ['RXCUI', 'CVX', 'SNOMED'];

    test('codeTypeOf reads the prefix before the colon', () => {
        expect(search.codeTypeOf('RXCUI:202488')).toBe('RXCUI');
        expect(search.codeTypeOf('no-prefix')).toBe('');
    });

    test('a drug code picked while the medication search is shown replaces the medication coding', () => {
        expect(search.planCodeSelection({
            medicationMode: true, codeType: 'RXCUI', allMedicationCodeTypes: all, titleIsEmpty: false
        })).toEqual({replaceMedicationCodes: true, setTitle: true, syncSearchBox: true});
    });

    test('an ICD10 code is appended and an existing title is kept', () => {
        expect(search.planCodeSelection({
            medicationMode: true, codeType: 'ICD10', allMedicationCodeTypes: all, titleIsEmpty: false
        })).toEqual({replaceMedicationCodes: false, setTitle: false, syncSearchBox: false});
    });

    test('an ICD10 code fills an empty title', () => {
        expect(search.planCodeSelection({
            medicationMode: true, codeType: 'ICD10', allMedicationCodeTypes: all, titleIsEmpty: true
        }).setTitle).toBe(true);
    });

    test('outside the medication search nothing is replaced', () => {
        expect(search.planCodeSelection({
            medicationMode: false, codeType: 'RXCUI', allMedicationCodeTypes: all, titleIsEmpty: false
        })).toEqual({replaceMedicationCodes: false, setTitle: false, syncSearchBox: false});
    });

    test('selectorCodeTypes puts the chosen database first without repeating it', () => {
        expect(search.selectorCodeTypes('RXCUI', ['ICD10', 'RXCUI', 'CVX'])).toEqual(['RXCUI', 'ICD10', 'CVX']);
    });

    test('buildSearchQuery carries the code type, the term and the CSRF token', () => {
        const query = new URLSearchParams(search.buildSearchQuery('RXCUI', 'aspirin 81', 'tok'));
        expect(query.get('what')).toBe('codes');
        expect(query.get('codetype')).toBe('RXCUI');
        expect(query.get('sSearch')).toBe('aspirin 81');
        expect(query.get('csrf_token_form')).toBe('tok');
        // find_code_dynamic_ajax.php includes inactive codes for any non-empty value: none is sent
        expect(query.has('inactive')).toBe(false);
    });
});

describe('init: picking codes in the selector popup', () => {
    let page;
    let widget;

    const optionValues = () => Array.from(document.forms[0].elements.form_selected_codes.options).map((o) => o.value);

    beforeEach(() => {
        document.body.innerHTML = `
            <form>
                <select name="form_selected_codes" multiple>
                    <option value="RXCUI:202488">RXCUI:202488 (Motrin)</option>
                    <option value="ICD10:M25.50">ICD10:M25.50 (Pain)</option>
                </select>
                <input name="form_title" value="Motrin">
                <input name="form_title_id" value="x">
            </form>
            <div id="issue_medication_search_wrap"
                data-medication-code-types='["RXCUI"]'
                data-all-medication-code-types='["RXCUI","CVX"]'
                data-all-selectable-code-types='["ICD10","RXCUI"]'
                data-messages='{"noResults":"none","selectCodes":"Select Codes"}'
                data-select-codes-url="select_codes.php?codetype=">
                <input id="issue_medication_search_input" value="Motrin">
                <div id="issue_medication_search_results"></div>
                <select id="issue_medication_database"><option value="RXCUI">RxNorm</option><option value="CVX">CVX</option></select>
            </div>`;
        const form = document.forms[0];
        page = {
            form: form,
            addSelectedCode: jest.fn((key, text) => {
                const option = document.createElement('option');
                option.value = key;
                option.textContent = text;
                form.elements.form_selected_codes.appendChild(option);
            }),
            updateDiagnosisFromSelectedCodes: jest.fn(),
            onAddCode: jest.fn(),
            dlgopen: jest.fn()
        };
        widget = search.init(page);
    });

    test('a drug code replaces the earlier medication code, keeps the others and sets the title', () => {
        widget.onCodeSelected('CVX', '140', 'Flu vaccine');
        expect(optionValues()).toEqual(['ICD10:M25.50', 'CVX:140']);
        expect(document.forms[0].elements.form_title.value).toBe('Flu vaccine');
        expect(document.forms[0].elements.form_title_id.value).toBe('');
        expect(document.getElementById('issue_medication_database').value).toBe('CVX');
        expect(document.getElementById('issue_medication_search_input').value).toBe('Flu vaccine');
    });

    test('an ICD10 code is appended: the medication code and the title stay', () => {
        widget.onCodeSelected('ICD10', 'R51', 'Headache');
        expect(optionValues()).toEqual(['RXCUI:202488', 'ICD10:M25.50', 'ICD10:R51']);
        expect(document.forms[0].elements.form_title.value).toBe('Motrin');
        expect(document.forms[0].elements.form_title_id.value).toBe('x');
    });

    test('the code selector opens with the chosen database first', () => {
        widget.openCodeSelector();
        expect(page.dlgopen).toHaveBeenCalledWith(
            'select_codes.php?codetype=RXCUI%2CICD10', '_blank', 985, 800, '', 'Select Codes'
        );
    });

    test('the stock selector is used when no medication database is active', () => {
        const database = document.getElementById('issue_medication_database');
        database.innerHTML = '';
        widget.openCodeSelector();
        expect(page.onAddCode).toHaveBeenCalled();
        expect(page.dlgopen).not.toHaveBeenCalled();
    });

    describe('with search results', () => {
        const flush = async () => {
            for (let i = 0; i < 5; i++) {
                await Promise.resolve();
            }
        };

        beforeEach(() => {
            jest.useFakeTimers();
            global.fetch = jest.fn(() => Promise.resolve({
                ok: true,
                json: () => Promise.resolve({aaData: [row('1191', 'Motrin 400 MG')]})
            }));
        });

        afterEach(() => {
            jest.useRealTimers();
            delete global.fetch;
        });

        const searchFinishes = async () => {
            document.getElementById('issue_medication_search_input').dispatchEvent(new Event('input'));
            await jest.advanceTimersByTimeAsync(300);
            await flush();
        };

        test('a result is chosen with a click, which a keyboard press on the focused button also gives', async () => {
            await searchFinishes();
            const button = document.querySelector('.issue-medication-result');
            expect(button).not.toBeNull();
            const press = new MouseEvent('mousedown', {bubbles: true, cancelable: true});
            button.dispatchEvent(press);
            expect(press.defaultPrevented).toBe(true);
            expect(optionValues()).toEqual(['RXCUI:202488', 'ICD10:M25.50']);
            button.click();
            expect(optionValues()).toEqual(['ICD10:M25.50', 'RXCUI:1191']);
            expect(document.forms[0].elements.form_title.value).toBe('Motrin 400 MG');
        });

        test('a code picked in the popup clears the results of a search that finished before it', async () => {
            await searchFinishes();
            expect(document.querySelectorAll('.issue-medication-result')).toHaveLength(1);
            widget.onCodeSelected('CVX', '140', 'Flu vaccine');
            expect(document.querySelectorAll('.issue-medication-result')).toHaveLength(0);
            expect(document.getElementById('issue_medication_search_results').style.display).toBe('none');
        });

        test('Escape and a click outside cancel a search that is still on its way', async () => {
            let release;
            // like fetch: an aborted request rejects with an AbortError
            global.fetch = jest.fn((url, init) => new Promise((resolve, reject) => {
                init.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), {name: 'AbortError'})));
                release = () => resolve({ok: true, json: () => Promise.resolve({aaData: [row('1191', 'Motrin 400 MG')]})});
            }));
            const input = document.getElementById('issue_medication_search_input');
            input.dispatchEvent(new Event('input'));
            await jest.advanceTimersByTimeAsync(300);
            input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
            release();
            await flush();
            expect(document.querySelectorAll('.issue-medication-result')).toHaveLength(0);

            input.dispatchEvent(new Event('input'));
            await jest.advanceTimersByTimeAsync(300);
            document.body.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
            release();
            await flush();
            expect(document.querySelectorAll('.issue-medication-result')).toHaveLength(0);
        });

        test('a diagnosis picked in the popup leaves the results alone', async () => {
            await searchFinishes();
            widget.onCodeSelected('ICD10', 'R51', 'Headache');
            expect(document.querySelectorAll('.issue-medication-result')).toHaveLength(1);
        });
    });

    test('the stock selector is used when the medication search is hidden', () => {
        document.getElementById('issue_medication_search_wrap').style.display = 'none';
        widget.openCodeSelector();
        expect(page.onAddCode).toHaveBeenCalled();
        expect(page.dlgopen).not.toHaveBeenCalled();
    });
});

describe('showFor', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="row_titles" style="display:none">
                <div id="standard_issue_titles"></div>
                <div id="issue_medication_search_wrap" style="display:none" data-medication-issue-type-index="3"></div>
            </div>`;
    });

    test('a medication issue shows the search and hides the stock titles', () => {
        search.showFor(3);
        expect(document.getElementById('issue_medication_search_wrap').style.display).toBe('');
        expect(document.getElementById('standard_issue_titles').style.display).toBe('none');
        expect(document.getElementById('row_titles').style.display).toBe('');
    });

    test('any other issue type shows the stock titles and hides the search', () => {
        search.showFor(3);
        search.showFor(1);
        expect(document.getElementById('issue_medication_search_wrap').style.display).toBe('none');
        expect(document.getElementById('standard_issue_titles').style.display).toBe('');
    });

    test('the index may be text, as the radio buttons of the page give it', () => {
        search.showFor('3');
        expect(document.getElementById('issue_medication_search_wrap').style.display).toBe('');
    });

    test('without the widget nothing fails', () => {
        document.getElementById('issue_medication_search_wrap').remove();
        expect(() => search.showFor(3)).not.toThrow();
    });
});
