/**
 * @jest-environment jsdom
 */

/**
 * Live patient search (public/js/patient-lookup/): the shared box, the appointment dialog's
 * Patient box, and the Patient Finder popup.
 *
 * Run with: npm run test:js -- tests/js/patient-lookup.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import {
    attachPatientLookup,
    detailText,
    fetchMatches,
    initials,
    lookupSettings,
    matchRanges,
    statusText,
} from '../../public/js/patient-lookup/patient-lookup.js';
import { setUpAppointmentPatient } from '../../public/js/patient-lookup/appointment-patient.js';
import { handToOpener, setUpFindPatient } from '../../public/js/patient-lookup/find-patient.js';

const labels = {
    dob: 'DOB %s',
    phone: 'Phone %s',
    id: 'ID %s',
    inactive: 'Inactive',
    deceased: 'Deceased',
    found: '%s patients found',
    none: 'No patients found',
    more: 'More patients match',
    moreSsn: 'More patients match, type more SSN digits',
    failed: 'The search failed',
    incomplete: 'Type 4 SSN digits',
    short: 'Type at least %s characters',
    deceasedConfirm: '%s is deceased. Choose anyway?',
};

function patient(overrides = {}) {
    return {
        pid: 7,
        externalId: 'P7',
        lname: 'Smith',
        fname: 'Jo',
        name: 'Smith, Jo',
        dob: '1980-03-14',
        dobText: '03/14/1980',
        phone: '555-444-3333',
        inactive: false,
        deceased: false,
        ...overrides,
    };
}

/** A fetch that answers each call with the next result, and remembers what was asked. */
function fakeFetch(...results) {
    const fn = jest.fn(async () => {
        const next = results.shift();
        if (next instanceof Error) {
            return { ok: false, status: 500, json: async () => ({}) };
        }
        return { ok: true, status: 200, json: async () => next ?? { patients: [], more: false } };
    });
    return fn;
}

function box() {
    document.body.innerHTML = '<form><input id="who" type="text" /></form>';
    return document.getElementById('who');
}

function options(overrides = {}) {
    return {
        endpoint: '/lookup',
        csrf: 'token',
        labels,
        onChoose: jest.fn(),
        delay: 0,
        ...overrides,
    };
}

function type(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

function key(input, name) {
    const event = new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true });
    input.dispatchEvent(event);
    return event;
}

function rows() {
    return [...document.querySelectorAll('[role="option"]')];
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('row text', () => {
    test('shows the DOB, phone and ID that the patient has', () => {
        expect(detailText(patient(), labels)).toBe('DOB 03/14/1980 · Phone 555-444-3333 · ID P7');
        expect(detailText(patient({ dobText: '', phone: '' }), labels)).toBe('ID P7');
    });

    test('finds the typed words at the start of the words in a name', () => {
        expect(matchRanges('Smith, Jo Ann', 'smi')).toEqual([[0, 3]]);
        expect(matchRanges('Smith, Jo Ann', 'ann smi')).toEqual([[0, 3], [10, 13]]);
        expect(matchRanges('Smith, Jo Ann', 'mit')).toEqual([]);
        expect(matchRanges('Van-Dyke, Al', 'dy')).toEqual([[4, 6]]);
        expect(matchRanges('Smith', '')).toEqual([]);
    });

    test('marks the right letters when lowercasing changes the length of the name', () => {
        // İ is one character, and two once lowercased.
        expect(matchRanges('İpek Ada', 'ada')).toEqual([[5, 8]]);
        expect(matchRanges('İpek Ada', 'İpek')).toEqual([[0, 4]]);
        expect(matchRanges('İpek Ada', 'i')).toEqual([[0, 1]]);
        expect(matchRanges('\u{10400}a, Jo', 'jo')).toEqual([[5, 7]]);
    });

    test('the initials are first and last name', () => {
        expect(initials(patient())).toBe('JS');
        expect(initials(patient({ fname: '', lname: 'smith' }))).toBe('S');
    });

    test('marks a deceased patient as deceased, not inactive', () => {
        expect(statusText(patient(), labels)).toBe('');
        expect(statusText(patient({ inactive: true }), labels)).toBe('Inactive');
        expect(statusText(patient({ inactive: true, deceased: true }), labels)).toBe('Deceased');
    });
});

describe('fetchMatches', () => {
    test('posts the term with the token, and reads the patients', async () => {
        const fetchFn = fakeFetch({ patients: [patient()], more: true });

        const result = await fetchMatches({ endpoint: '/lookup', csrf: 'token', term: 'smi', by: '', fetchFn });

        const [url, init] = fetchFn.mock.calls[0];
        expect(url).toBe('/lookup');
        expect(init.method).toBe('POST');
        expect(Object.fromEntries(init.body)).toEqual({ patient_lookup: '1', term: 'smi', by: '', csrf_token_form: 'token' });
        expect(result).toEqual({ patients: [patient()], more: true, incomplete: false });
    });

    test('a failed answer throws', async () => {
        await expect(fetchMatches({ endpoint: '/x', csrf: 't', term: 'smi', by: '', fetchFn: fakeFetch(new Error()) }))
            .rejects.toThrow('Patient search failed: 500');
    });
});

describe('lookupSettings', () => {
    test('reads the data attributes', () => {
        document.body.innerHTML = `<div data-lookup-endpoint="/e" data-lookup-csrf="t" data-lookup-min-length="3" data-lookup-labels='{"none":"No one"}'></div>`;
        expect(lookupSettings(document.body.firstElementChild)).toEqual({ endpoint: '/e', csrf: 't', minLength: 3, labels: { none: 'No one' } });
    });

    test.each([['missing', ''], ['not a number', ' data-lookup-min-length="x"'], ['zero', ' data-lookup-min-length="0"']])(
        'a %s minimum searches from one character',
        (_name, attribute) => {
            document.body.innerHTML = `<div${attribute}></div>`;
            expect(lookupSettings(document.body.firstElementChild).minLength).toBe(1);
        }
    );
});

describe('attachPatientLookup', () => {
    test('fewer characters than the minimum asks for more, and does not search', async () => {
        const input = box();
        const fetchFn = fakeFetch({ patients: [patient()], more: false });
        const lookup = attachPatientLookup(input, options({ fetchFn, minLength: 3 }));

        input.value = 'sm';
        await lookup.search();

        expect(fetchFn).not.toHaveBeenCalled();
        expect(document.querySelector('.patient-lookup-incomplete').textContent).toBe('Type at least 3 characters');
        expect(document.querySelector('[role="status"]').textContent).toBe('Type at least 3 characters');
        expect(rows()).toHaveLength(0);

        input.value = 'smi';
        await lookup.search();

        expect(fetchFn).toHaveBeenCalledTimes(1);
        expect(document.querySelector('.patient-lookup-incomplete')).toBeNull();
        expect(rows()).toHaveLength(1);
    });

    test('typing past the minimum takes the note back at once, even if the box is left', async () => {
        const input = box();
        const fetchFn = fakeFetch();
        const lookup = attachPatientLookup(input, options({ fetchFn, minLength: 3, inline: true, delay: 1000 }));
        input.value = 'sm';
        await lookup.search();
        expect(document.querySelector('.patient-lookup-incomplete')).not.toBeNull();

        type(input, 'smith');
        input.dispatchEvent(new Event('blur'));

        expect(document.querySelector('.patient-lookup-incomplete')).toBeNull();
        expect(document.querySelector('[role="status"]').textContent).toBe('');
        expect(fetchFn).not.toHaveBeenCalled();
    });

    test('an empty box with a minimum shows nothing', async () => {
        const input = box();
        const fetchFn = fakeFetch();
        const lookup = attachPatientLookup(input, options({ fetchFn, minLength: 3 }));

        input.value = '  ';
        await lookup.search();

        expect(fetchFn).not.toHaveBeenCalled();
        expect(document.querySelector('.patient-lookup-incomplete')).toBeNull();
    });

    test('the minimum does not apply to an SSN search, which the server checks', async () => {
        const input = box();
        const fetchFn = fakeFetch({ patients: [], more: false, incomplete: true });
        const lookup = attachPatientLookup(input, options({ fetchFn, minLength: 5, by: () => 'ssn' }));

        input.value = '67';
        await lookup.search();

        expect(fetchFn).toHaveBeenCalledTimes(1);
        expect(document.querySelector('.patient-lookup-incomplete').textContent).toBe('Type 4 SSN digits');
    });

    test('makes the box a combobox with a hidden list', () => {
        const input = box();
        attachPatientLookup(input, options({ fetchFn: fakeFetch() }));

        const list = document.getElementById(input.getAttribute('aria-controls'));
        expect(input.getAttribute('role')).toBe('combobox');
        expect(input.getAttribute('aria-expanded')).toBe('false');
        expect(input.getAttribute('autocomplete')).toBe('off');
        expect(list.getAttribute('role')).toBe('listbox');
        expect(list.hidden).toBe(true);
    });

    test('lists the patients found, marked, with a count for screen readers', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({
            fetchFn: fakeFetch({ patients: [patient(), patient({ pid: 8, name: 'Smith, Al', inactive: true })], more: true }),
        }));
        input.value = 'smi';

        await lookup.search();

        expect(input.getAttribute('aria-expanded')).toBe('true');
        expect(rows().map((row) => row.querySelector('.patient-lookup-name').textContent)).toEqual(['Smith, Jo', 'Smith, Al']);
        expect(rows()[1].classList.contains('patient-lookup-unavailable')).toBe(true);
        expect(rows()[1].querySelector('.patient-lookup-status').textContent).toBe('Inactive');
        expect(document.querySelector('.patient-lookup-more').textContent).toBe('More patients match');
        expect(document.querySelector('[role="status"]').textContent).toBe('2 patients found');
    });

    test('an SSN search with more matches asks for more of the SSN', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({
            by: () => 'ssn',
            fetchFn: fakeFetch({ patients: [patient()], more: true }),
        }));
        input.value = '6789';

        await lookup.search();

        expect(document.querySelector('.patient-lookup-more').textContent).toBe('More patients match, type more SSN digits');
    });

    test('an inline list says when no one matches', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({ inline: true, fetchFn: fakeFetch({ patients: [], more: false }) }));
        input.value = 'zzz';

        await lookup.search();

        expect(document.querySelector('.patient-lookup-none').textContent).toBe('No patients found');
    });

    test('a dropdown stays closed when no one matches, and says so to screen readers', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({ fetchFn: fakeFetch({ patients: [], more: false }) }));
        input.value = 'zzz';

        await lookup.search();

        expect(document.querySelector('[role="listbox"]').hidden).toBe(true);
        expect(document.querySelector('[role="status"]').textContent).toBe(labels.none);
    });

    test('leaving the box while a search is on its way keeps the list closed', async () => {
        const input = box();
        let answer;
        const fetchFn = jest.fn(() => new Promise((resolve) => {
            answer = () => resolve({ ok: true, status: 200, json: async () => ({ patients: [patient()], more: false }) });
        }));
        const lookup = attachPatientLookup(input, options({ fetchFn }));
        input.value = 'smi';

        const searching = lookup.search();
        input.dispatchEvent(new Event('blur'));
        answer();
        await searching;

        expect(document.querySelector('[role="listbox"]').hidden).toBe(true);
        // Coming back and asking again shows the list.
        fetchFn.mockImplementation(fakeFetch({ patients: [patient()], more: false }));
        await lookup.search();
        expect(document.querySelector('[role="listbox"]').hidden).toBe(false);
    });

    test('going back to the text on screen drops the search for other text', async () => {
        const input = box();
        let answerBrown;
        const fetchFn = jest.fn()
            .mockImplementationOnce(async () => ({ ok: true, json: async () => ({ patients: [patient()], more: false }) }))
            .mockImplementationOnce(() => new Promise((resolve) => {
                answerBrown = resolve;
            }));
        const lookup = attachPatientLookup(input, options({ fetchFn }));

        input.value = 'smi';
        await lookup.search();
        input.value = 'bro';
        const brown = lookup.search();
        input.value = 'smi';
        await lookup.search();
        answerBrown({ ok: true, json: async () => ({ patients: [], more: false }) });
        await brown;

        expect(fetchFn).toHaveBeenCalledTimes(2);
        expect(rows().map((row) => row.querySelector('.patient-lookup-name').textContent)).toEqual(['Smith, Jo']);
        expect(document.querySelector('[role="status"]').textContent).toBe('1 patients found');
    });

    test('an answer for text the box no longer holds is not shown', async () => {
        const input = box();
        let answer;
        const fetchFn = jest.fn(() => new Promise((resolve) => {
            answer = resolve;
        }));
        const lookup = attachPatientLookup(input, options({ fetchFn }));

        input.value = 'bro';
        const searching = lookup.search();
        input.value = 'brow';
        answer({ ok: true, json: async () => ({ patients: [patient({ name: 'Brown, Al' })], more: false }) });
        await searching;

        expect(rows()).toEqual([]);
    });

    test('a row for earlier text cannot be clicked, and is dimmed', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({
            onChoose,
            delay: 10000,
            fetchFn: fakeFetch({ patients: [patient()], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        type(input, 'brown');
        expect(document.querySelector('[role="listbox"]').classList.contains('patient-lookup-stale')).toBe(true);
        rows()[0].click();

        expect(onChoose).not.toHaveBeenCalled();
    });

    test('a failed search leaves nothing highlighted', async () => {
        const input = box();
        const spy = jest.spyOn(console, 'error').mockImplementation(() => {});
        let by = '';
        const lookup = attachPatientLookup(input, options({
            by: () => by,
            inline: true,
            fetchFn: fakeFetch({ patients: [patient()], more: false }, new Error()),
        }));
        input.value = 'smi';
        await lookup.search();
        expect(input.hasAttribute('aria-activedescendant')).toBe(true);

        by = 'ssn';
        await lookup.search();

        expect(input.hasAttribute('aria-activedescendant')).toBe(false);
        spy.mockRestore();
    });

    test('a name is shown as text, never as markup', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({
            fetchFn: fakeFetch({ patients: [patient({ name: '<img src=x onerror=alert(1)>' })], more: false }),
        }));
        input.value = 'smi';

        await lookup.search();

        expect(document.querySelector('img')).toBeNull();
        expect(rows()[0].querySelector('.patient-lookup-name').textContent).toBe('<img src=x onerror=alert(1)>');
    });

    test('typing searches after a pause', async () => {
        jest.useFakeTimers();
        try {
            const input = box();
            const fetchFn = fakeFetch();
            attachPatientLookup(input, options({ fetchFn, delay: 250 }));

            type(input, 'sm');
            type(input, 'smi');
            jest.advanceTimersByTime(249);
            expect(fetchFn).not.toHaveBeenCalled();
            jest.advanceTimersByTime(1);

            expect(fetchFn).toHaveBeenCalledTimes(1);
            expect(Object.fromEntries(fetchFn.mock.calls[0][1].body).term).toBe('smi');
        } finally {
            jest.useRealTimers();
        }
    });

    test.each([
        ['an inline list is still searched after the box is left', true, 1],
        ['a dropdown is not searched after the box is left', false, 0],
    ])('%s', (name, inline, searches) => {
        jest.useFakeTimers();
        try {
            const input = box();
            const fetchFn = fakeFetch();
            attachPatientLookup(input, options({ fetchFn, inline, delay: 250 }));

            type(input, 'smi');
            input.dispatchEvent(new Event('blur'));
            jest.advanceTimersByTime(250);

            expect(fetchFn).toHaveBeenCalledTimes(searches);
        } finally {
            jest.useRealTimers();
        }
    });

    test('one letter is searched', async () => {
        const input = box();
        const fetchFn = fakeFetch({ patients: [patient()], more: false });
        const lookup = attachPatientLookup(input, options({ fetchFn }));
        input.value = 's';
        await lookup.search();

        expect(Object.fromEntries(fetchFn.mock.calls[0][1].body).term).toBe('s');
        expect(rows()).toHaveLength(1);
    });

    test('emptying the box is not searched and closes the list', async () => {
        const input = box();
        const fetchFn = fakeFetch({ patients: [patient()], more: false });
        const onResults = jest.fn();
        const lookup = attachPatientLookup(input, options({ fetchFn, onResults }));
        input.value = 'smi';
        await lookup.search();

        input.value = '  ';
        await lookup.search();

        expect(fetchFn).toHaveBeenCalledTimes(1);
        expect(rows()).toEqual([]);
        expect(input.getAttribute('aria-expanded')).toBe('false');
        expect(onResults).toHaveBeenLastCalledWith(null);
    });

    test('an answer to an older search is ignored', async () => {
        const input = box();
        let answerFirst;
        const fetchFn = jest.fn()
            .mockImplementationOnce(() => new Promise((resolve) => {
                answerFirst = resolve;
            }))
            .mockImplementationOnce(async () => ({ ok: true, json: async () => ({ patients: [patient({ name: 'Second' })], more: false }) }));
        const lookup = attachPatientLookup(input, options({ fetchFn }));

        input.value = 'smi';
        const first = lookup.search();
        input.value = 'smit';
        await lookup.search();
        answerFirst({ ok: true, json: async () => ({ patients: [patient({ name: 'First' })], more: false }) });
        await first;

        expect(rows().map((row) => row.querySelector('.patient-lookup-name').textContent)).toEqual(['Second']);
    });

    test('a failed search says so', async () => {
        const input = box();
        const spy = jest.spyOn(console, 'error').mockImplementation(() => {});
        const lookup = attachPatientLookup(input, options({ fetchFn: fakeFetch(new Error()) }));
        input.value = 'smi';

        await lookup.search();

        expect(document.querySelector('.patient-lookup-failed').textContent).toBe('The search failed');
        spy.mockRestore();
    });

    test('a failed search for earlier text says nothing, and that text can be searched again', async () => {
        const input = box();
        const spy = jest.spyOn(console, 'error').mockImplementation(() => {});
        const onResults = jest.fn();
        let failBrown;
        const fetchFn = jest.fn()
            .mockImplementationOnce(() => new Promise((resolve, reject) => {
                failBrown = reject;
            }))
            .mockImplementation(async () => ({ ok: true, json: async () => ({ patients: [patient()], more: false }) }));
        const lookup = attachPatientLookup(input, options({ fetchFn, onResults }));
        input.value = 'brown';
        const brown = lookup.search();

        input.value = 'smith';
        failBrown(new Error());
        await brown;

        expect(document.querySelector('.patient-lookup-failed')).toBeNull();
        expect(onResults).not.toHaveBeenCalled();

        input.value = 'brown';
        await lookup.search();
        expect(fetchFn).toHaveBeenCalledTimes(2);
        expect(rows()).toHaveLength(1);
        spy.mockRestore();
    });

    test('a row shows initials, the matched part of the name, and its details', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({
            fetchFn: fakeFetch({
                patients: [patient(), patient({ pid: 8, name: 'Smith, Al', fname: 'Al', inactive: true, deceased: true })],
                more: false,
            }),
        }));
        input.value = 'smi';
        await lookup.search();

        const [first, second] = rows();
        expect(first.querySelector('.patient-lookup-avatar').textContent).toBe('JS');
        expect(first.querySelector('.patient-lookup-match').textContent).toBe('Smi');
        expect(first.querySelector('.patient-lookup-name').textContent).toBe('Smith, Jo');
        expect([...first.querySelectorAll('.patient-lookup-value')].map((v) => v.textContent))
            .toEqual(['03/14/1980', '555-444-3333', 'P7']);
        expect(first.querySelector('.patient-lookup-details').title).toBe('DOB 03/14/1980 · Phone 555-444-3333 · ID P7');
        expect(second.querySelector('.patient-lookup-status').classList.contains('badge-dark')).toBe(true);
    });

    test('a phone number that matched is marked', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({ fetchFn: fakeFetch({ patients: [patient()], more: false }) }));
        input.value = '(555) 444';
        await lookup.search();

        expect([...rows()[0].querySelectorAll('.patient-lookup-match')].map((m) => m.textContent)).toEqual(['555-444-3333']);
    });

    test('the first patient is ready for Enter', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({
            onChoose,
            fetchFn: fakeFetch({ patients: [patient(), patient({ pid: 8, name: 'Smith, Al' })], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        expect(input.getAttribute('aria-activedescendant')).toBe(rows()[0].id);
        key(input, 'Enter');

        expect(onChoose).toHaveBeenCalledWith(expect.objectContaining({ pid: 7 }));
    });

    test('after more typing, Enter never chooses from the list for the earlier text', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({
            onChoose,
            delay: 10000,
            fetchFn: fakeFetch({ patients: [patient()], more: false }, { patients: [], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        type(input, 'smix');
        expect(input.hasAttribute('aria-activedescendant')).toBe(false);
        key(input, 'Enter');

        expect(onChoose).not.toHaveBeenCalled();
    });

    test('the arrow keys move through the list and Enter chooses', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({
            onChoose,
            fetchFn: fakeFetch({ patients: [patient(), patient({ pid: 8, name: 'Smith, Al' })], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        key(input, 'ArrowDown');
        expect(input.getAttribute('aria-activedescendant')).toBe(rows()[1].id);
        expect(rows()[1].getAttribute('aria-selected')).toBe('true');
        key(input, 'ArrowUp');
        expect(input.getAttribute('aria-activedescendant')).toBe(rows()[0].id);
        key(input, 'ArrowDown');
        const enter = key(input, 'Enter');

        expect(enter.defaultPrevented).toBe(true);
        expect(onChoose).toHaveBeenCalledWith(expect.objectContaining({ pid: 8 }));
        expect(input.value).toBe('Smith, Al');
        expect(input.getAttribute('aria-expanded')).toBe('false');
    });

    test('Enter with nothing highlighted never submits the form', async () => {
        const input = box();
        attachPatientLookup(input, options({ fetchFn: fakeFetch() }));
        input.value = 'smi';

        expect(key(input, 'Enter').defaultPrevented).toBe(true);
    });

    test('keys pressed while an input method composes are left to it', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({
            onChoose,
            fetchFn: fakeFetch({ patients: [patient(), patient({ pid: 8 })], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        for (const name of ['ArrowDown', 'Enter', 'Escape']) {
            const event = new KeyboardEvent('keydown', { key: name, isComposing: true, bubbles: true, cancelable: true });
            input.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }

        expect(input.getAttribute('aria-activedescendant')).toBe(rows()[0].id);
        expect(input.getAttribute('aria-expanded')).toBe('true');
        expect(onChoose).not.toHaveBeenCalled();
    });

    test('Escape closes the list', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({ fetchFn: fakeFetch({ patients: [patient()], more: false }) }));
        input.value = 'smi';
        await lookup.search();

        key(input, 'Escape');

        expect(input.getAttribute('aria-expanded')).toBe('false');
    });

    test('a click chooses', async () => {
        const input = box();
        const onChoose = jest.fn();
        const lookup = attachPatientLookup(input, options({ onChoose, fetchFn: fakeFetch({ patients: [patient()], more: false }) }));
        input.value = 'smi';
        await lookup.search();

        const down = new MouseEvent('mousedown', { bubbles: true, cancelable: true });
        rows()[0].dispatchEvent(down);
        rows()[0].click();

        expect(down.defaultPrevented).toBe(true);
        expect(onChoose).toHaveBeenCalledWith(patient());
    });

    test('a deceased patient is chosen only when the person confirms', async () => {
        const input = box();
        const onChoose = jest.fn();
        const confirmFn = jest.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        const lookup = attachPatientLookup(input, options({
            onChoose,
            confirmFn,
            fetchFn: fakeFetch({ patients: [patient({ deceased: true, inactive: true })], more: false }),
        }));
        input.value = 'smi';
        await lookup.search();

        rows()[0].click();
        expect(confirmFn).toHaveBeenCalledWith('Smith, Jo is deceased. Choose anyway?');
        expect(onChoose).not.toHaveBeenCalled();
        rows()[0].click();
        expect(onChoose).toHaveBeenCalledTimes(1);
    });

    test('changing the text after a choice tells the page once', async () => {
        const input = box();
        const onEdit = jest.fn();
        const lookup = attachPatientLookup(input, options({ onEdit, fetchFn: fakeFetch({ patients: [patient()], more: false }) }));
        input.value = 'smi';
        await lookup.search();
        rows()[0].click();

        type(input, 'Smith, J');
        type(input, 'Smith, ');

        expect(onEdit).toHaveBeenCalledTimes(1);
    });

    test('an inline list stays open and has the first patient ready', async () => {
        const input = box();
        const lookup = attachPatientLookup(input, options({ inline: true, fetchFn: fakeFetch({ patients: [patient()], more: false }) }));
        input.value = 'smi';
        await lookup.search();

        input.dispatchEvent(new Event('blur'));
        key(input, 'Escape');

        expect(document.querySelector('[role="listbox"]').hidden).toBe(false);
        expect(input.getAttribute('aria-activedescendant')).toBe(rows()[0].id);
    });
});

describe('the appointment dialog', () => {
    function dialog(pid = '', { canAdd = true } = {}) {
        const add = '<p class="patient-lookup-add" hidden>None.'
            + (canAdd ? ' <a href="#" class="patient-lookup-add-link">Add</a>' : '')
            + '</p>';
        document.body.innerHTML = `
            <form>
                <input type="hidden" name="resname" value="empty" />
                <div class="patient-lookup" data-patient-lookup="appointment" data-choose-patient="Choose one" data-lookup-endpoint="/e" data-lookup-csrf="t"
                    data-lookup-labels='${JSON.stringify(labels)}'>
                    <input name="form_patient" id="form_patient" value="${pid ? 'Smith, Jo' : ''}" />
                    ${add}
                </div>
                <input type="hidden" name="form_pid" value="${pid}" />
                <input type="hidden" name="form_action" value="save" />
                <input name="form_followup_interval" value="2 weeks" />
                <input type="button" id="form_save" />
                <input type="button" id="form_duplicate" />
                <div id="recurr_popup">
                    <input type="button" id="all_events" />
                    <input type="button" id="future_events" />
                    <input type="button" id="current_event" />
                    <input type="button" id="recurr_cancel" />
                </div>
            </form>`;
        const form = document.forms[0];
        form.submit = jest.fn();
        const win = {
            setpatient: jest.fn((id) => {
                form.elements.form_pid.value = id;
                form.elements.form_patient.value = 'set by setpatient';
                form.dispatchEvent(new CustomEvent('openemr:appointment:patient:set', { bubbles: true }));
            }),
            top: { restoreSession: jest.fn() },
            alert: jest.fn(),
        };
        return { form, win, group: document.querySelector('[data-patient-lookup]') };
    }

    test('a chosen patient goes to setpatient(), with the full name kept in the box', async () => {
        const { form, win, group } = dialog();
        const lookup = setUpAppointmentPatient(group, win, {
            delay: 0,
            fetchFn: fakeFetch({ patients: [patient({ name: 'Smith, Jo Ann' })], more: false }),
        });
        form.elements.form_patient.value = 'smi';
        await lookup.search();

        rows()[0].click();

        expect(win.setpatient).toHaveBeenCalledWith('7', 'Smith', 'Jo', '1980-03-14');
        expect(form.elements.form_pid.value).toBe('7');
        expect(form.elements.form_patient.value).toBe('Smith, Jo Ann');
        expect(form.elements.form_patient.nextElementSibling.getAttribute('role')).toBe('listbox');
        expect(group.querySelector('.patient-lookup-add').hidden).toBe(true);
    });

    test('editing the name of a saved patient clears the patient', () => {
        const { form, win, group } = dialog('7');
        setUpAppointmentPatient(group, win, { delay: 0, fetchFn: fakeFetch() });

        type(form.elements.form_patient, 'Smith, J');

        expect(form.elements.form_pid.value).toBe('');
    });

    test('a patient set through setpatient() is cleared by editing too', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { delay: 0, fetchFn: fakeFetch() });

        win.setpatient('9', 'Brown', 'Al', '');
        type(form.elements.form_patient, 'Brow');

        expect(form.elements.form_pid.value).toBe('');
    });

    // setpatient() (interface/main/calendar/add_edit_event.js) drops the follow-up when
    // form_pid holds another patient, so it must hold the patient named before the edit.
    test.each([
        ['another patient', '3', '3'],
        ['the same patient', '7', '7'],
        ['the first patient', '', ''],
    ])('choosing %s after an edit tells setpatient() who was there before', async (_name, saved, before) => {
        const { form, win, group } = dialog(saved);
        const seen = [];
        const { setpatient } = win;
        win.setpatient = (...args) => {
            seen.push(form.elements.form_pid.value);
            setpatient(...args);
        };
        const lookup = setUpAppointmentPatient(group, win, {
            delay: 1000,
            fetchFn: fakeFetch({ patients: [patient()], more: false }),
        });
        type(form.elements.form_patient, 'sm');
        type(form.elements.form_patient, 'smi');
        expect(form.elements.form_pid.value).toBe('');
        await lookup.search();

        rows()[0].click();

        expect(seen).toEqual([before]);
        expect(form.elements.form_pid.value).toBe('7');
    });

    /** Click as a mouse does: the press moves the focus out of the box, then the click lands. */
    function mouseClick(element) {
        document.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        document.activeElement.blur();
        element.click();
    }

    /** The dialog with patient 7 in the box, and the box clicked for a new search. */
    function clicked(...results) {
        const parts = dialog('7');
        const lookup = setUpAppointmentPatient(parts.group, parts.win, { delay: 1000, fetchFn: fakeFetch(...results) });
        const input = parts.form.elements.form_patient;
        input.focus();
        input.click();
        return { ...parts, input, lookup, pid: parts.form.elements.form_pid };
    }

    test('clicking the name empties the box for a new search, but not what is typed after', () => {
        const { input, pid } = clicked();
        expect(input.value).toBe('');
        expect(pid.value).toBe('');

        type(input, 'smi');
        input.click();

        expect(input.value).toBe('smi');
    });

    test('leaving the box without a choice puts the patient back, and takes the list away', async () => {
        const { form, group, input, lookup, pid } = clicked({ patients: [], more: false });
        type(input, 'zz');
        await lookup.search();
        expect(group.querySelector('.patient-lookup-add').hidden).toBe(false);

        input.blur();

        expect(input.value).toBe('Smith, Jo');
        expect(pid.value).toBe('7');
        expect(form.elements.form_followup_interval.value).toBe('2 weeks');
        expect(group.querySelector('.patient-lookup-add').hidden).toBe(true);
        // It is chosen again: the next edit clears it.
        type(input, 'Smith, J');
        expect(pid.value).toBe('');
    });

    test('a patient chosen after the click is the one put back later', async () => {
        const { form, input, lookup } = clicked({ patients: [patient({ pid: 9, name: 'Brown, Al' })], more: false });
        type(input, 'bro');
        await lookup.search();
        rows()[0].click();

        input.click();
        input.blur();

        expect(input.value).toBe('Brown, Al');
        expect(form.elements.form_pid.value).toBe('9');
    });

    test('leaving a box that had no patient empties it, with its "No patients found"', async () => {
        const { form, win, group } = dialog();
        const lookup = setUpAppointmentPatient(group, win, { delay: 1000, fetchFn: fakeFetch({ patients: [], more: false }) });
        const input = form.elements.form_patient;
        input.focus();
        type(input, 'zz');
        await lookup.search();

        input.blur();

        expect(input.value).toBe('');
        expect(form.elements.form_pid.value).toBe('');
        expect(group.querySelector('.patient-lookup-add').hidden).toBe(true);
    });

    test('Save clicked from a search in a box that had no patient is stopped once', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { delay: 1000, fetchFn: fakeFetch() });
        const saved = jest.fn();
        const save = document.getElementById('form_save');
        save.addEventListener('click', saved);
        form.elements.form_patient.focus();
        type(form.elements.form_patient, 'smi');

        mouseClick(save);
        expect(saved).not.toHaveBeenCalled();
        expect(win.alert).toHaveBeenCalledTimes(1);
        expect(form.elements.form_patient.value).toBe('');

        // Nothing was typed since: the dialog's own validation answers from here.
        mouseClick(save);
        expect(saved).toHaveBeenCalledTimes(1);
    });

    test('moving to the add link, or to another window, keeps the search', () => {
        const { group, input } = clicked();
        type(input, 'zz');

        group.querySelector('.patient-lookup-add').hidden = false;
        group.querySelector('.patient-lookup-add-link').focus();
        expect(input.value).toBe('zz');

        input.focus();
        // A window that loses the focus leaves the box the active element.
        input.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
        expect(input.value).toBe('zz');
    });

    test.each(['form_save', 'form_duplicate', 'all_events', 'future_events', 'current_event'])(
        'a click from an unfinished search to %s is stopped once, with the patient put back',
        (id) => {
            const { form, win, input, pid } = clicked();
            const button = document.getElementById(id);
            const saved = jest.fn();
            button.addEventListener('click', saved);
            type(input, 'Brown');

            mouseClick(button);

            expect(saved).not.toHaveBeenCalled();
            expect(win.alert).toHaveBeenCalledTimes(1);
            expect(input.value).toBe('Smith, Jo');
            expect(pid.value).toBe('7');
            expect(form.elements.form_followup_interval.value).toBe('2 weeks');

            mouseClick(button);
            expect(saved).toHaveBeenCalledTimes(1);
        }
    );

    test.each(['form_save', 'all_events'])('%s is stopped while the box is emptied, even if it was not left', (id) => {
        const { win } = clicked();
        const saved = jest.fn();
        document.getElementById(id).addEventListener('click', saved);

        document.getElementById(id).click();

        expect(saved).not.toHaveBeenCalled();
        expect(win.alert).toHaveBeenCalledTimes(1);
    });

    test('after leaving the box for something else, Save goes ahead with the patient put back', () => {
        const { win, input } = clicked();
        const saved = jest.fn();
        document.getElementById('form_save').addEventListener('click', saved);
        input.blur();

        mouseClick(document.getElementById('form_save'));

        expect(saved).toHaveBeenCalledTimes(1);
        expect(win.alert).not.toHaveBeenCalled();
    });

    test('choosing without an edit leaves the patient setpatient() compares with alone', async () => {
        const { form, win, group } = dialog('3');
        const lookup = setUpAppointmentPatient(group, win, {
            delay: 1000,
            fetchFn: fakeFetch({ patients: [patient()], more: false }),
        });
        type(form.elements.form_patient, 'smi');
        win.setpatient('9', 'Brown', 'Al', '');
        let before = null;
        win.setpatient = () => {
            before = form.elements.form_pid.value;
        };
        await lookup.search();

        rows()[0].click();

        expect(before).toBe('9');
    });

    test('when no one matches, the list stays closed and adding a patient is offered', async () => {
        const { form, win, group } = dialog();
        const lookup = setUpAppointmentPatient(group, win, {
            delay: 0,
            fetchFn: fakeFetch({ patients: [], more: false }, { patients: [patient()], more: false }),
        });
        form.elements.form_patient.value = 'zz';
        await lookup.search();

        const add = group.querySelector('.patient-lookup-add');
        expect(add.hidden).toBe(false);
        expect(document.querySelector('[role="listbox"]').hidden).toBe(true);
        expect(document.querySelector('[role="status"]').textContent).toBe(labels.none);

        form.elements.form_patient.value = 'smi';
        await lookup.search();
        expect(add.hidden).toBe(true);
        expect(rows()).toHaveLength(1);
    });

    test('typing takes back "No patients found" and the add link at once, even if the box is left', async () => {
        const { form, win, group } = dialog();
        const lookup = setUpAppointmentPatient(group, win, { delay: 1000, fetchFn: fakeFetch({ patients: [], more: false }) });
        form.elements.form_patient.value = 'zz';
        await lookup.search();
        const add = group.querySelector('.patient-lookup-add');
        expect(add.hidden).toBe(false);

        type(form.elements.form_patient, 'smi');
        form.elements.form_patient.dispatchEvent(new Event('blur'));

        expect(add.hidden).toBe(true);
        expect(document.querySelector('[role="status"]').textContent).toBe('');
    });

    test('the add link asks the dialog to open the new patient page, and nothing else', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { fetchFn: fakeFetch() });
        // Left by Save when the repeating-appointment question was cancelled.
        form.elements.form_action.value = 'save';

        group.querySelector('.patient-lookup-add-link').click();

        expect(form.elements.resname.value).toBe('noresult');
        expect(form.elements.form_action.value).toBe('');
        expect(win.top.restoreSession).toHaveBeenCalled();
        expect(form.submit).toHaveBeenCalled();
    });

    test('someone who may not add patients is told no one matches, with no link', async () => {
        const { form, win, group } = dialog('', { canAdd: false });
        const lookup = setUpAppointmentPatient(group, win, {
            delay: 0,
            fetchFn: fakeFetch({ patients: [], more: false }),
        });
        form.elements.form_patient.value = 'zz';
        await lookup.search();

        expect(document.querySelector('[role="listbox"]').hidden).toBe(true);
        expect(group.querySelector('.patient-lookup-add').hidden).toBe(false);
        expect(group.querySelector('.patient-lookup-add-link')).toBeNull();
    });

    test('Save and Create Duplicate stop while the box names a patient not chosen', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { fetchFn: fakeFetch() });
        const saved = jest.fn();
        document.getElementById('form_save').addEventListener('click', saved);
        document.getElementById('form_duplicate').addEventListener('click', saved);

        type(form.elements.form_patient, 'Smith, J');
        document.getElementById('form_save').click();
        document.getElementById('form_duplicate').click();

        expect(saved).not.toHaveBeenCalled();
        expect(win.alert).toHaveBeenCalledWith('Choose one');
    });

    test('the buttons that finish saving a repeating appointment stop too, and give the form back', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { fetchFn: fakeFetch() });
        const saved = jest.fn();
        const cancelled = jest.fn();
        ['all_events', 'future_events', 'current_event'].forEach((id) => document.getElementById(id).addEventListener('click', saved));
        document.getElementById('recurr_cancel').addEventListener('click', cancelled);

        type(form.elements.form_patient, 'Smith, J');
        ['all_events', 'future_events', 'current_event'].forEach((id) => document.getElementById(id).click());

        expect(saved).not.toHaveBeenCalled();
        expect(win.alert).toHaveBeenCalledTimes(3);
        expect(cancelled).toHaveBeenCalledTimes(3);
        // The save it was finishing is dropped, so the add link cannot submit it.
        expect(form.elements.form_action.value).toBe('');
    });

    test('deleting a repeating appointment needs no patient', () => {
        const { form, win, group } = dialog();
        setUpAppointmentPatient(group, win, { fetchFn: fakeFetch() });
        const deleted = jest.fn();
        document.getElementById('all_events').addEventListener('click', deleted);

        type(form.elements.form_patient, 'Smith, J');
        form.elements.form_action.value = 'delete';
        document.getElementById('all_events').click();

        expect(deleted).toHaveBeenCalled();
        expect(win.alert).not.toHaveBeenCalled();
    });

    // The dialog's own validation asks for a patient, where a site keeps that rule.
    test.each([['a chosen patient', '7'], ['none from the start', '']])('Save goes ahead with %s', (_name, savedPid) => {
        const { win, group } = dialog(savedPid);
        setUpAppointmentPatient(group, win, { fetchFn: fakeFetch() });
        const saved = jest.fn();
        document.getElementById('form_save').addEventListener('click', saved);

        document.getElementById('form_save').click();

        expect(saved).toHaveBeenCalledTimes(1);
        expect(win.alert).not.toHaveBeenCalled();
    });

    test('a page without the box is left alone', () => {
        document.body.innerHTML = '<div data-patient-lookup="appointment"></div>';
        expect(setUpAppointmentPatient(document.body.firstElementChild, {})).toBeNull();
    });
});

describe('the Patient Finder popup', () => {
    function popup(withAdd = true) {
        document.body.innerHTML = `
            <div data-patient-lookup="finder" data-closed-message="Closed" data-lookup-endpoint="/e" data-lookup-csrf="t"
                data-lookup-labels='${JSON.stringify(labels)}'>
                <div class="form-row">
                    <select id="searchby"><option value="">Any</option><option value="ssn">SSN</option></select>
                    <input id="searchparm" />
                </div>
                ${withAdd ? '<p class="patient-finder-add" hidden><a class="noresult" href="#">Add</a></p>' : ''}
            </div>`;
        return document.querySelector('[data-patient-lookup]');
    }

    function popupWindow(opener) {
        return { opener, alert: jest.fn(), dlgclose: jest.fn() };
    }

    /** An opener with theform, which can add a patient when it has a resname field. */
    function openerWithForm(field = 'resname') {
        const page = document.implementation.createHTMLDocument('');
        page.body.innerHTML = `<form name="theform"><input name="${field}" value="empty" /></form>`;
        return { document: page };
    }

    test('after the add link, the opener is asked to add a patient and the popup closes', () => {
        document.body.innerHTML = '<form name="theform"><input name="resname" value="empty" /></form>';
        const form = document.forms[0];
        form.submit = jest.fn();
        const root = document.createElement('div');
        root.dataset.noResult = '1';
        const win = { opener: { document }, close: jest.fn() };

        expect(setUpFindPatient(root, win)).toBeNull();

        expect(form.elements.resname.value).toBe('noresult');
        expect(form.submit).toHaveBeenCalled();
        expect(win.close).toHaveBeenCalled();
    });

    test('a chosen patient goes to the opener, and the popup closes', () => {
        const opener = { closed: false, setpatient: jest.fn() };
        const win = popupWindow(opener);

        handToOpener(patient(), win, 'Closed');

        expect(opener.setpatient).toHaveBeenCalledWith('7', 'Smith', 'Jo', '1980-03-14');
        expect(win.dlgclose).toHaveBeenCalled();
        expect(win.alert).not.toHaveBeenCalled();
    });

    test('a closed opener is reported', () => {
        const win = popupWindow({ closed: true, setpatient: jest.fn() });

        handToOpener(patient(), win, 'Closed');

        expect(win.alert).toHaveBeenCalledWith('Closed');
        expect(win.dlgclose).toHaveBeenCalled();
    });

    test('the SSN menu searches the SSN, and no match offers to add a patient', async () => {
        const root = popup();
        const fetchFn = fakeFetch({ patients: [], more: false }, { patients: [patient()], more: false });
        const lookup = setUpFindPatient(root, popupWindow(openerWithForm()), { delay: 0, fetchFn });
        const input = document.getElementById('searchparm');
        const searchBy = document.getElementById('searchby');
        const add = root.querySelector('.patient-finder-add');

        input.value = '6789';
        searchBy.value = 'ssn';
        searchBy.dispatchEvent(new Event('change'));
        await Promise.resolve();
        await Promise.resolve();
        await Promise.resolve();

        expect(Object.fromEntries(fetchFn.mock.calls[0][1].body).by).toBe('ssn');
        expect(add.hidden).toBe(false);
        expect(root.querySelector('.form-row').nextElementSibling.classList.contains('patient-lookup-inline')).toBe(true);

        searchBy.value = '';
        await lookup.search();
        expect(add.hidden).toBe(true);
    });

    test('too few SSN digits asks for more, and does not offer to add a patient', async () => {
        const root = popup();
        const fetchFn = fakeFetch({ patients: [], more: false, incomplete: true });
        const lookup = setUpFindPatient(root, popupWindow(openerWithForm()), { delay: 0, fetchFn });
        const input = document.getElementById('searchparm');
        document.getElementById('searchby').value = 'ssn';

        input.value = '678';
        await lookup.search();

        expect(root.querySelector('.patient-finder-add').hidden).toBe(true);
        expect(root.querySelector('.patient-lookup-incomplete').textContent).toBe('Type 4 SSN digits');
        expect(root.querySelector('.patient-lookup-none')).toBeNull();
        expect(document.querySelector('[role="status"]').textContent).toBe('Type 4 SSN digits');
    });

    test('typing in the popup hides the add link and the old "No patients found" at once', async () => {
        const root = popup();
        const lookup = setUpFindPatient(root, popupWindow(openerWithForm()), { delay: 1000, fetchFn: fakeFetch({ patients: [], more: false }) });
        const input = document.getElementById('searchparm');
        const add = root.querySelector('.patient-finder-add');
        input.value = 'zz';
        await lookup.search();
        expect(add.hidden).toBe(false);
        expect(root.querySelector('.patient-lookup-none')).not.toBeNull();

        type(input, 'smi');

        expect(add.hidden).toBe(true);
        expect(root.querySelector('.patient-lookup-none')).toBeNull();
    });

    test('changing the kind of search hides the add link at once', async () => {
        const root = popup();
        const lookup = setUpFindPatient(root, popupWindow(openerWithForm()), { fetchFn: fakeFetch({ patients: [], more: false }) });
        const searchBy = document.getElementById('searchby');
        const add = root.querySelector('.patient-finder-add');
        document.getElementById('searchparm').value = '6789';
        await lookup.search();
        expect(add.hidden).toBe(false);

        searchBy.value = 'ssn';
        searchBy.dispatchEvent(new Event('change'));

        expect(add.hidden).toBe(true);
    });

    test.each([
        ['has no form', { document: document.implementation.createHTMLDocument('') }],
        ['has a form that cannot add a patient', openerWithForm('other')],
        ['is gone', null],
    ])('no match does not offer to add a patient when the opener %s', async (name, opener) => {
        const root = popup();
        const lookup = setUpFindPatient(root, popupWindow(opener), { fetchFn: fakeFetch({ patients: [], more: false }) });
        document.getElementById('searchparm').value = 'zz';

        await lookup.search();

        expect(root.querySelector('.patient-lookup-none')).not.toBeNull();
        expect(root.querySelector('.patient-finder-add').hidden).toBe(true);
    });

    test('a popup without the add link still searches', async () => {
        const root = popup(false);
        const lookup = setUpFindPatient(root, popupWindow(null), { fetchFn: fakeFetch({ patients: [], more: false }) });
        document.getElementById('searchparm').value = 'smi';

        await lookup.search();

        expect(document.querySelector('.patient-lookup-none')).not.toBeNull();
    });
});
