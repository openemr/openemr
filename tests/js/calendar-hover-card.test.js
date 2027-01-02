/**
 * @jest-environment jsdom
 */

/**
 * Calendar hover box (library/js/calendarHoverCard.js): the box of an appointment, a Visit
 * List patient or a block opens after the pointer rests on it or at once on keyboard focus,
 * shows its fields as text, and its buttons edit the appointment and open the chart. A single
 * patient appointment's box also changes its date, time, provider, facility and category in
 * place, has a Reschedule menu with preset dates and a date picker, and undoes its last change.
 *
 * Run with: npm run test:js -- tests/js/calendar-hover-card.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const hoverCard = new Function(
    fs.readFileSync(path.resolve(__dirname, '../../library/js/appointmentReasons.js'), 'utf8') +
    fs.readFileSync(path.resolve(__dirname, '../../library/js/calendarHoverCard.js'), 'utf8') +
    '\nreturn { pcHoverCardData, pcBuildHoverCard, pcBuildReschedule, pcBuildChoices, pcPlaceHoverCard, pcSetUpHoverCards };'
)();

const LABELS = {
    visitList: 'Visit List', order: 'Order #', stop: 'Stop #', date: 'Date', time: 'Time', provider: 'Provider',
    facility: 'Facility', category: 'Category', status: 'Status', phoneCell: 'Mobile Phone',
    reason: 'Reason', comment: 'Comment', followup: 'Follow-up', patients: 'Patients'
};
const TEXT = { edit: 'Edit Appointment', editBlock: 'Edit Block', openPatient: 'Open patient', openGroup: 'Open group', details: 'Details' };

const OFFER = {
    eid: 60, from: '2026-03-09',
    options: [
        { label: '1 week', date: '2026-03-16', dateText: 'Mon 03/16/2026' },
        { label: '2 months', date: '2026-05-09', dateText: 'Sat 05/09/2026' }
    ]
};
const PATIENT = {
    kind: 'patient', heading: 'Park, Sam', pid: 12, gid: 0,
    fields: { comment: '<b>gate</b> & dog', time: '13:30–14:00', status: '@ Arrived', repeats: 'Repeating appointment' },
    reschedule: OFFER,
    change: { time: '13:30', provider: '7', facility: '3', category: '9', status: '@', comment: '<b>gate</b> & dog' }
};
const ROW = {
    kind: 'patient', heading: 'Kerr, Lee', pid: 542, gid: 0,
    fields: { visitList: 'Visit List 9:00am–12:00pm', order: '1' }
};
const BLOCK = { kind: 'block', heading: 'Home Visits', pid: 0, gid: 0, fields: { patients: '2' } };

function attr(data) {
    return JSON.stringify(data).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
}

function setUp(overrides) {
    document.body.innerHTML =
        '<div id="bigCal">' +
        '  <div class="event" id="appt" title="old tooltip" data-hover="' + attr(PATIENT) + '">' +
        '    <a class="link_title" href="#" title="link tooltip">Park, Sam</a>' +
        '  </div>' +
        '  <div class="event" id="lunch" title="Lunch" data-hover="' + attr({ kind: 'event', heading: 'Lunch', pid: 0, gid: 0, fields: {} }) + '">Lunch</div>' +
        '  <div class="event event_visit_list" id="block" data-hover="' + attr(BLOCK) + '">' +
        '    <div class="visit-list-header"><button type="button" class="visit-list-title" title="Click to edit">Home Visits</button>' +
        '      <button type="button" class="visit-list-add" title="Add a patient">+</button></div>' +
        '    <ol><li class="visit-list-entry" id="row" data-hover="' + attr(ROW) + '">' +
        '      <button type="button" class="visit-list-sequence">#1</button></li></ol>' +
        '  </div>' +
        '  <div class="event" id="broken" data-hover="{not json">x</div>' +
        '  <a id="outside" href="#">elsewhere</a>' +
        '</div>';
    const calls = [];
    // Set up on the container, which each test replaces, so no test sees another's listeners.
    const api = hoverCard.pcSetUpHoverCards(document.getElementById('bigCal'), Object.assign({
        labels: LABELS,
        text: TEXT,
        delay: 300,
        hideDelay: 200,
        edit: (element) => calls.push(['edit', element.id]),
        openPatient: (pid) => calls.push(['patient', pid]),
        openGroup: (gid) => calls.push(['group', gid])
    }, overrides || {}));
    return { api, calls, card: api.card };
}

function mouse(type, target, related, extra) {
    target.dispatchEvent(new MouseEvent(type, Object.assign({
        bubbles: true, clientX: 50, clientY: 60, relatedTarget: related || null
    }, extra || {})));
}

function key(target, name, shift) {
    const event = new KeyboardEvent('keydown', { key: name, shiftKey: !!shift, bubbles: true, cancelable: true });
    target.dispatchEvent(event);
    return event;
}

beforeEach(() => {
    jest.useFakeTimers();
});

afterEach(() => {
    jest.useRealTimers();
});

describe('pcHoverCardData', () => {
    test('reads the JSON of data-hover, or null when there is none or it is broken', () => {
        const element = document.createElement('div');
        expect(hoverCard.pcHoverCardData(element)).toBeNull();
        element.setAttribute('data-hover', '{bad');
        expect(hoverCard.pcHoverCardData(element)).toBeNull();
        element.setAttribute('data-hover', '{"fields":{}}');
        expect(hoverCard.pcHoverCardData(element)).toBeNull();
        element.setAttribute('data-hover', JSON.stringify(BLOCK));
        expect(hoverCard.pcHoverCardData(element)).toEqual(BLOCK);
    });
});

describe('pcBuildHoverCard', () => {
    test('shows the fields in a fixed order, as text, with a note for an unlabeled field', () => {
        const card = document.createElement('div');
        hoverCard.pcBuildHoverCard(card, PATIENT, { labels: LABELS, text: TEXT });

        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
        expect(card.getAttribute('aria-label')).toBe('Park, Sam');
        const terms = Array.from(card.querySelectorAll('dt')).map((dt) => dt.textContent);
        expect(terms).toEqual(['Time', 'Status', 'Comment']);
        expect(card.querySelector('.pc-hover-comment dd').textContent).toBe('<b>gate</b> & dog');
        expect(card.querySelector('b')).toBeNull();
        expect(card.querySelector('.pc-hover-note').textContent).toBe('Repeating appointment');
        const actions = Array.from(card.querySelectorAll('.pc-hover-actions button')).map((b) => b.textContent);
        expect(actions).toEqual(['Edit Appointment']);
        expect(card.querySelector('.pc-hover-value')).toBeNull();
    });

    test('the heading opens the chart: an icon before the name, and the name itself', () => {
        const card = document.createElement('div');
        hoverCard.pcBuildHoverCard(card, PATIENT, { labels: LABELS, text: TEXT });
        const header = card.querySelector('.pc-hover-header');
        const icon = header.querySelector('.pc-hover-icon');
        expect(header.firstElementChild).toBe(icon);
        expect(icon.getAttribute('data-pc-hover-action')).toBe('patient');
        expect(icon.getAttribute('aria-label')).toBe('Open patient');
        expect(icon.querySelector('i').className).toBe('fa fa-circle-user');
        const name = header.querySelector('.pc-hover-heading');
        expect(name.tagName).toBe('BUTTON');
        expect(name.getAttribute('data-pc-hover-action')).toBe('patient');
        expect(header.querySelector('[data-pc-hover-action="undo"]')).toBeNull();
    });

    test('a block has only Edit Block and a plain heading; a group\'s heading opens the group', () => {
        const card = document.createElement('div');
        hoverCard.pcBuildHoverCard(card, BLOCK, { labels: LABELS, text: TEXT });
        expect(Array.from(card.querySelectorAll('button')).map((b) => b.textContent)).toEqual(['Edit Block']);
        expect(card.querySelector('.pc-hover-heading').tagName).toBe('DIV');

        hoverCard.pcBuildHoverCard(card, { kind: 'group', heading: 'Group', pid: 0, gid: 5, fields: {} }, { labels: LABELS, text: TEXT });
        expect(card.querySelector('.pc-hover-icon').getAttribute('aria-label')).toBe('Open group');
        expect(card.querySelector('.pc-hover-heading').getAttribute('data-pc-hover-action')).toBe('group');
    });

    test('rules set the status and notes, then the patient lines, apart from the lines above', () => {
        const card = document.createElement('div');
        const labels = Object.assign({}, LABELS, { born: 'DOB', address: 'Address' });
        const fields = Object.assign({}, PATIENT.fields, { born: '1950', address: '1 Main St' });
        hoverCard.pcBuildHoverCard(card, Object.assign({}, PATIENT, { fields: fields }), { labels: labels, text: TEXT });
        const divided = Array.from(card.querySelectorAll('.pc-hover-divider')).map((row) => row.querySelector('dt').textContent);
        expect(divided).toEqual(['Status', 'DOB']);

        // With no status, the rule goes on the first of its group that shows.
        const noStatus = Object.assign({}, fields);
        delete noStatus.status;
        hoverCard.pcBuildHoverCard(card, Object.assign({}, PATIENT, { fields: noStatus }), { labels: labels, text: TEXT });
        expect(Array.from(card.querySelectorAll('.pc-hover-divider'), (row) => row.querySelector('dt').textContent)).toEqual(['Comment', 'DOB']);

        hoverCard.pcBuildHoverCard(card, { kind: 'patient', heading: 'X', pid: 1, gid: 0, fields: { born: '1950' } }, { labels: labels, text: TEXT });
        expect(card.querySelector('.pc-hover-divider')).toBeNull();
    });

    test('Reschedule on the left, Edit Appointment on the right; changeable lines are buttons', () => {
        const card = document.createElement('div');
        const config = { labels: LABELS, text: TEXT, reschedule: () => {}, change: () => {}, options: () => {} };
        hoverCard.pcBuildHoverCard(card, PATIENT, config);
        const actions = Array.from(card.querySelectorAll('.pc-hover-actions button')).map((b) => b.getAttribute('data-pc-hover-action'));
        expect(actions).toEqual(['reschedule', 'edit']);
        const lines = Array.from(card.querySelectorAll('.pc-hover-value')).map((b) => b.getAttribute('data-field'));
        expect(lines).toEqual(['date', 'time', 'provider', 'facility', 'category', 'status', 'comment']);
        expect(card.querySelector('[data-field="time"]').textContent).toBe('13:30–14:00');
        expect(card.querySelector('[data-field="provider"]').textContent).toBe('—');
        expect(card.querySelector('[data-field="time"]').getAttribute('aria-label')).toBe('Change %s'.replace('%s', 'Time') + ': 13:30–14:00');

        hoverCard.pcBuildHoverCard(card, Object.assign({}, PATIENT, { change: Object.assign({}, PATIENT.change, { time: '' }) }), config);
        expect(card.querySelector('[data-field="time"]')).toBeNull();
        expect(card.querySelector('.pc-hover-time dd').textContent).toBe('13:30–14:00');
    });
});

describe('pcPlaceHoverCard', () => {
    function card(width, height) {
        const element = document.createElement('div');
        Object.defineProperty(element, 'offsetWidth', { value: width });
        Object.defineProperty(element, 'offsetHeight', { value: height });
        return element;
    }

    beforeEach(() => {
        window.innerWidth = 1000;
        window.innerHeight = 600;
    });

    test('to the right of the element, level with the pointer', () => {
        const element = card(200, 100);
        hoverCard.pcPlaceHoverCard(element, { left: 100, right: 300, top: 50, bottom: 70 }, { x: 150, y: 60 });
        expect(element.style.left).toBe('308px');
        expect(element.style.top).toBe('44px');
    });

    test('to the left when there is no room on the right', () => {
        const element = card(200, 100);
        hoverCard.pcPlaceHoverCard(element, { left: 700, right: 900, top: 50, bottom: 70 }, null);
        expect(element.style.left).toBe('492px');
        expect(element.style.top).toBe('34px');
    });

    test('below the pointer for an element too wide for either side, above when no room below', () => {
        const element = card(300, 100);
        hoverCard.pcPlaceHoverCard(element, { left: 20, right: 980, top: 50, bottom: 70 }, { x: 400, y: 60 });
        expect(element.style.left).toBe('412px');
        expect(element.style.top).toBe('76px');

        hoverCard.pcPlaceHoverCard(element, { left: 20, right: 980, top: 500, bottom: 560 }, { x: 400, y: 550 });
        expect(element.style.top).toBe('442px');
    });

    test('kept inside the window', () => {
        const element = card(200, 100);
        hoverCard.pcPlaceHoverCard(element, { left: 100, right: 300, top: 590, bottom: 599 }, { x: 150, y: 595 });
        expect(element.style.top).toBe('492px');
    });
});

describe('pcSetUpHoverCards', () => {
    test('removes the plain tooltips, except the + button, and makes plain events focusable', () => {
        setUp();
        expect(document.getElementById('appt').hasAttribute('title')).toBe(false);
        expect(document.querySelector('.link_title').hasAttribute('title')).toBe(false);
        expect(document.querySelector('.visit-list-title').hasAttribute('title')).toBe(false);
        expect(document.querySelector('.visit-list-add').getAttribute('title')).toBe('Add a patient');
        expect(document.getElementById('lunch').getAttribute('tabindex')).toBe('0');
        expect(document.getElementById('appt').hasAttribute('tabindex')).toBe(false);
        expect(document.getElementById('block').hasAttribute('tabindex')).toBe(false);
    });

    test('opens after the pointer rests, not before', () => {
        const { card } = setUp();
        mouse('mouseover', document.querySelector('.link_title'));
        jest.advanceTimersByTime(299);
        expect(card.hidden).toBe(true);
        jest.advanceTimersByTime(1);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
    });

    test('passing over without resting opens nothing', () => {
        const { card } = setUp();
        const appt = document.getElementById('appt');
        mouse('mouseover', appt);
        mouse('mouseout', appt, document.getElementById('outside'));
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(true);
    });

    test('a row inside a block gets its own box, the block its box elsewhere', () => {
        const { card } = setUp();
        mouse('mouseover', document.querySelector('.visit-list-sequence'));
        jest.advanceTimersByTime(300);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Kerr, Lee');

        mouse('mouseout', document.getElementById('row'), document.querySelector('.visit-list-header'));
        mouse('mouseover', document.querySelector('.visit-list-header'));
        jest.advanceTimersByTime(300);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Home Visits');
    });

    test('stays open while the pointer is over the box, closes after it leaves', () => {
        const { card } = setUp();
        const appt = document.getElementById('appt');
        mouse('mouseover', appt);
        jest.advanceTimersByTime(300);

        mouse('mouseout', appt, document.getElementById('outside'));
        card.dispatchEvent(new MouseEvent('mouseenter'));
        jest.advanceTimersByTime(500);
        expect(card.hidden).toBe(false);

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(199);
        expect(card.hidden).toBe(false);
        jest.advanceTimersByTime(1);
        expect(card.hidden).toBe(true);
    });

    test('does not open while a mouse button is held (a drag)', () => {
        const { card } = setUp();
        mouse('mouseover', document.getElementById('appt'), null, { buttons: 1 });
        jest.advanceTimersByTime(300);
        expect(card.hidden).toBe(true);
    });

    test('a broken data-hover opens nothing', () => {
        const { card } = setUp();
        mouse('mouseover', document.getElementById('broken'));
        jest.advanceTimersByTime(300);
        expect(card.hidden).toBe(true);
    });

    test('the buttons edit the appointment and open the chart', () => {
        const { api, calls, card } = setUp();
        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        card.querySelector('[data-pc-hover-action="edit"]').click();
        expect(card.hidden).toBe(true);

        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        card.querySelector('.pc-hover-icon[data-pc-hover-action="patient"]').click();

        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        card.querySelector('.pc-hover-heading').click();

        api.show(document.getElementById('row'), { x: 10, y: 10 });
        card.querySelector('[data-pc-hover-action="edit"]').click();
        expect(calls).toEqual([['edit', 'appt'], ['patient', 12], ['patient', 12], ['edit', 'row']]);
    });

    test('focus opens the box at once and describes the focused element', () => {
        const { card } = setUp();
        const link = document.querySelector('.link_title');
        link.focus();
        expect(card.hidden).toBe(false);
        expect(link.getAttribute('aria-describedby')).toBe('pc_hover_card');

        document.getElementById('outside').focus();
        expect(card.hidden).toBe(true);
        expect(link.hasAttribute('aria-describedby')).toBe(false);
    });

    test('Tab goes into the box and past its last button back out; Shift+Tab goes back', () => {
        const { card } = setUp();
        const link = document.querySelector('.link_title');
        link.focus();

        expect(key(link, 'Tab').defaultPrevented).toBe(true);
        const buttons = card.querySelectorAll('button');
        expect(document.activeElement).toBe(buttons[0]);

        expect(key(buttons[0], 'Tab', true).defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(link);
        expect(card.hidden).toBe(false);

        // Focus back on the link drew the box again, with new buttons.
        key(link, 'Tab');
        const all = card.querySelectorAll('button');
        const last = all[all.length - 1];
        last.focus();
        expect(key(last, 'Tab').defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(link);
        expect(card.hidden).toBe(true);

        // The box stays closed, so the next Tab moves on as usual.
        expect(key(link, 'Tab').defaultPrevented).toBe(false);
    });

    test('Escape closes the box and returns focus without opening it again', () => {
        const { card } = setUp();
        const link = document.querySelector('.link_title');
        link.focus();
        key(link, 'Tab');
        key(document.activeElement, 'Escape');
        expect(card.hidden).toBe(true);
        expect(document.activeElement).toBe(link);
    });

    test('Enter on a focusable event edits it', () => {
        const { calls } = setUp();
        const lunch = document.getElementById('lunch');
        lunch.focus();
        key(lunch, 'Enter');
        expect(calls).toEqual([['edit', 'lunch']]);
    });

    test('a click elsewhere or a scroll closes the box', () => {
        const { api, card } = setUp();
        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        mouse('mousedown', document.getElementById('outside'));
        expect(card.hidden).toBe(true);

        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        document.getElementById('bigCal').dispatchEvent(new Event('scroll'));
        expect(card.hidden).toBe(true);
    });

    test('the box stays open while keyboard focus is in it, even after the pointer leaves', () => {
        const { api, card } = setUp();
        const appt = document.getElementById('appt');
        api.show(appt, { x: 10, y: 10 });
        card.querySelector('button').focus();
        key(card.querySelector('button'), 'Shift');
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(500);
        expect(card.hidden).toBe(false);
    });

    test('a box with focus in it is not replaced by the pointer resting elsewhere', () => {
        const { api, card } = setUp();
        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        card.querySelector('button').focus();
        mouse('mouseover', document.getElementById('lunch'));
        jest.advanceTimersByTime(300);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
    });

    test('a click elsewhere or a scroll before the box opens cancels it', () => {
        const { card } = setUp();
        mouse('mouseover', document.getElementById('appt'));
        mouse('mousedown', document.getElementById('outside'));
        jest.advanceTimersByTime(300);
        expect(card.hidden).toBe(true);

        mouse('mouseover', document.getElementById('appt'));
        document.getElementById('bigCal').dispatchEvent(new Event('scroll'));
        jest.advanceTimersByTime(300);
        expect(card.hidden).toBe(true);
    });
});


const EDIT_TEXT = Object.assign({}, TEXT, {
    reschedule: 'Reschedule', rescheduleTitle: 'Reschedule Appointment', rescheduleOther: 'Other date',
    moveTo: 'Move to %s?', move: 'Move', moving: 'Moving...', back: 'Back', undo: 'Undo last change',
    changeLine: 'Change %s', changeTitle: 'Change %s', loading: 'Loading...', saving: 'Saving...',
    search: 'Search', noMatch: 'No matches', save: 'Save', cancel: 'Cancel',
    failed: { changed: 'Someone else changed it.', too_long: 'Too long.', too_long_followup: 'Follow-up too long.', provider_unavailable: 'Not available.' }, failedOther: 'Not moved.', failedChange: 'Not changed.'
});

const PROVIDERS = {
    current: '7',
    options: [
        { value: '7', label: 'Rivera, Alex', text: 'Alex Rivera' },
        { value: '8', label: 'Lee, Dana', text: 'Dana Lee' }
    ]
};

function answer(result) {
    return result instanceof Promise ? result : Promise.resolve(result);
}

// A box with everything a calendar that saves changes gives it. Each call is recorded.
function setUpEditing(results, extra) {
    const calls = { moves: [], changes: [], options: [], redraws: 0 };
    const given = Object.assign({ move: { saved: true }, change: { saved: true }, options: PROVIDERS }, results || {});
    const setup = setUp(Object.assign({
        text: EDIT_TEXT,
        reschedule: (move) => {
            calls.moves.push(move);
            return answer(typeof given.move === 'function' ? given.move(move) : given.move);
        },
        options: (line) => {
            calls.options.push(line);
            return answer(typeof given.options === 'function' ? given.options(line) : given.options);
        },
        change: (line) => {
            calls.changes.push(line);
            return answer(typeof given.change === 'function' ? given.change(line) : given.change);
        },
        changed: () => {
            calls.redraws += 1;
        }
    }, extra || {}));
    setup.api.show(document.getElementById('appt'), { x: 10, y: 10 });
    return Object.assign(setup, { calls });
}

function button(card, action) {
    return card.querySelector('[data-pc-hover-action="' + action + '"]');
}

function line(card, field) {
    return card.querySelector('[data-field="' + field + '"]');
}

function title(card) {
    const element = card.querySelector('.pc-hover-panel-title');
    return element ? element.textContent : null;
}

async function settle() {
    for (let i = 0; i < 6; i++) {
        await Promise.resolve();
    }
}

describe('Reschedule', () => {
    test('only a box with an offer, and a calendar that saves moves, has a Reschedule button', () => {
        const { api, card } = setUpEditing();
        expect(button(card, 'reschedule').textContent).toBe('Reschedule');

        api.show(document.getElementById('row'), null);
        expect(button(card, 'reschedule')).toBeNull();

        const plain = setUp();
        plain.api.show(document.getElementById('appt'), null);
        expect(button(plain.card, 'reschedule')).toBeNull();
    });

    test('the list takes the box\'s place under a title, lists the intervals and Other date, and keeps the box open', () => {
        const { card } = setUpEditing();
        button(card, 'reschedule').click();

        expect(title(card)).toBe('Reschedule Appointment');
        expect(card.querySelector('.pc-hover-fields')).toBeNull();
        const options = Array.from(card.querySelectorAll('.pc-hover-choice')).map((option) => option.textContent);
        expect(options).toEqual(['1 weekMon 03/16/2026', '2 monthsSat 05/09/2026', 'Other date']);
        expect(document.activeElement).toBe(card.querySelector('.pc-hover-choice'));

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        mouse('mouseover', document.getElementById('lunch'));
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(false);
        expect(title(card)).toBe('Reschedule Appointment');

        button(card, 'back').click();
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
        expect(document.activeElement).toBe(button(card, 'reschedule'));
    });

    test('an interval asks once, moves the appointment, and comes back to the box with the new date and undo', async () => {
        const { card, calls } = setUpEditing();
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Move to Mon 03/16/2026?');
        expect(calls.moves).toEqual([]);

        button(card, 'rs-move').click();
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Moving...');
        expect(button(card, 'rs-move').disabled).toBe(true);
        await settle();

        expect(calls.moves).toEqual([{ eid: 60, from: '2026-03-09', to: '2026-03-16', anyway: false, sure: false }]);
        expect(calls.redraws).toBe(1);
        expect(card.hidden).toBe(false);
        expect(line(card, 'date').textContent).toBe('Mon 03/16/2026');
        expect(button(card, 'undo')).not.toBeNull();
        expect(document.activeElement).toBe(button(card, 'reschedule'));
    });

    test('Back from a question returns to the list', () => {
        const { card } = setUpEditing();
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-05-09"]').click();
        button(card, 'back').click();
        expect(card.querySelectorAll('.pc-hover-choice')).toHaveLength(3);
    });

    test('a refused move says why, and a failed or thrown request says it was not moved', async () => {
        const moveTo = async (setup) => {
            button(setup.card, 'reschedule').click();
            setup.card.querySelector('[data-date="2026-03-16"]').click();
            button(setup.card, 'rs-move').click();
            await settle();
            return setup.card.querySelector('.pc-hover-error').textContent;
        };
        const refused = setUpEditing({ move: { saved: false, reason: 'changed' } });
        expect(await moveTo(refused)).toBe('Someone else changed it.');
        expect(refused.calls.redraws).toBe(0);
        expect(refused.card.hidden).toBe(false);

        expect(await moveTo(setUpEditing({ move: () => Promise.reject(new Error('offline')) }))).toBe('Not moved.');
        expect(await moveTo(setUpEditing({ move: () => { throw new Error('no session'); } }))).toBe('Not moved.');
    });

    test('Other date shows the calendar\'s date picker; a picked date asks before it moves', async () => {
        let pick = null;
        const { card, calls } = setUpEditing({}, {
            datePicker: (container, onPick, from) => {
                container.appendChild(document.createElement('table'));
                container.setAttribute('data-from', from);
                pick = onPick;
            }
        });
        button(card, 'reschedule').click();
        button(card, 'rs-other').click();
        expect(card.querySelector('.pc-hover-picker table')).not.toBeNull();
        expect(card.querySelector('.pc-hover-picker').getAttribute('data-from')).toBe('2026-03-09');

        pick('2026-04-14', 'Tue 04/14/2026');
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Move to Tue 04/14/2026?');
        button(card, 'rs-move').click();
        await settle();
        expect(calls.moves).toEqual([{ eid: 60, from: '2026-03-09', to: '2026-04-14', anyway: false, sure: false }]);
    });

    test('without a date picker, Other date uses the browser\'s date field', () => {
        const { card } = setUpEditing();
        button(card, 'reschedule').click();
        button(card, 'rs-other').click();
        const input = card.querySelector('.pc-hover-picker input[type="date"]');
        input.value = '2026-04-14';
        input.dispatchEvent(new Event('change'));
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Move to 2026-04-14?');
    });

    test('Escape closes the box and its list', () => {
        const { card } = setUpEditing();
        button(card, 'reschedule').click();
        key(card.querySelector('.pc-hover-choice'), 'Escape');
        expect(card.hidden).toBe(true);
    });

    // The box's height as jsdom can't work it out: a held size, or 250 for the card itself.
    function sizeBox(card) {
        Object.defineProperty(card, 'offsetHeight', {
            configurable: true,
            get: () => parseFloat(card.style.height) || parseFloat(card.style.minHeight) || 250
        });
        Object.defineProperty(card, 'offsetWidth', { configurable: true, get: () => parseFloat(card.style.width) || 300 });
    }

    test('a list takes the box place at its size, so the box stays where it is', () => {
        const { api, card } = setUpEditing();
        window.innerHeight = 600;
        sizeBox(card);
        api.show(document.getElementById('appt'), { x: 10, y: 80 });
        const top = card.style.top;
        const left = card.style.left;

        button(card, 'reschedule').click();
        expect(card.style.top).toBe(top);
        expect(card.style.left).toBe(left);
        expect(card.style.height).toBe('250px');
        expect(card.style.width).toBe('300px');
        expect(card.classList.contains('pc-hover-holding')).toBe(true);

        button(card, 'back').click();
        expect(card.style.top).toBe(top);
        expect(card.style.left).toBe(left);
        expect(card.style.height).toBe('');
        expect(card.classList.contains('pc-hover-holding')).toBe(false);
        delete card.offsetHeight;
        delete card.offsetWidth;
    });

    test('a date picker may make the box taller, and the box then stays on screen', () => {
        const { api, card } = setUpEditing();
        window.innerHeight = 600;
        sizeBox(card);
        api.show(document.getElementById('appt'), { x: 10, y: 500 });
        expect(card.style.top).toBe('342px');

        button(card, 'reschedule').click();
        expect(card.style.top).toBe('342px');
        Object.defineProperty(card, 'offsetHeight', { configurable: true, get: () => 400 });
        button(card, 'rs-other').click();
        expect(card.style.height).toBe('');
        expect(card.style.minHeight).toBe('250px');
        expect(card.style.top).toBe('192px');
        delete card.offsetHeight;
        delete card.offsetWidth;
    });

    test('the next box opens at its own size', () => {
        const { api, card } = setUpEditing();
        button(card, 'reschedule').click();
        api.hide();
        api.show(document.getElementById('lunch'), { x: 10, y: 10 });
        expect(card.style.height).toBe('');
        expect(card.style.width).toBe('');
        expect(card.classList.contains('pc-hover-holding')).toBe(false);
    });

    test('a save that ends after the box moved on leaves the new box alone, and still redraws', async () => {
        let finish = null;
        const { api, card, calls } = setUpEditing({ move: new Promise((resolve) => { finish = resolve; }) });
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();

        api.hide();
        api.show(document.getElementById('lunch'), { x: 10, y: 10 });
        finish({ saved: true });
        await settle();

        expect(calls.redraws).toBe(1);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Lunch');
    });

    test('a refused save that ends after the box moved on shows no message in the new box', async () => {
        let finish = null;
        const { api, card, calls } = setUpEditing({ move: new Promise((resolve) => { finish = resolve; }) });
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();

        api.hide();
        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        finish({ saved: false, reason: 'changed' });
        await settle();

        expect(calls.redraws).toBe(0);
        expect(card.querySelector('.pc-hover-error')).toBeNull();
        expect(card.querySelector('.pc-hover-fields')).not.toBeNull();
    });
});

describe('Editing the comment in place', () => {
    function editor(card) {
        return card.querySelector('.pc-hover-inline-input');
    }

    test('the comment line becomes a text box where it is; Save keeps the box and shows the new comment', async () => {
        const { card, calls } = setUpEditing();
        window.innerHeight = 900;
        const top = card.style.top;
        line(card, 'comment').click();

        expect(title(card)).toBeNull();
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
        expect(editor(card).value).toBe('<b>gate</b> & dog');
        expect(document.activeElement).toBe(editor(card));
        expect(card.style.top).toBe(top);

        editor(card).value = '  Gate code\n4411 ';
        button(card, 'inline-save').click();
        expect(editor(card).disabled).toBe(true);
        await settle();

        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'comment', expect: '<b>gate</b> & dog', value: 'Gate code 4411' }]);
        expect(editor(card)).toBeNull();
        expect(line(card, 'comment').textContent).toBe('Gate code 4411');
        expect(document.activeElement).toBe(line(card, 'comment'));
        expect(calls.redraws).toBe(1);
    });

    test('Enter that picks an input method candidate does not save', () => {
        const { card, calls } = setUpEditing();
        line(card, 'comment').click();
        editor(card).value = 'Nihongo';
        const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
        Object.defineProperty(event, 'isComposing', { value: true });
        editor(card).dispatchEvent(event);
        expect(calls.changes).toEqual([]);
        expect(editor(card)).not.toBeNull();
    });

    test('Enter saves, Escape leaves the text box and keeps the box open', async () => {
        const { card, calls } = setUpEditing();
        line(card, 'comment').click();
        editor(card).value = 'Bring meds';
        key(editor(card), 'Escape');
        expect(card.hidden).toBe(false);
        expect(editor(card)).toBeNull();
        expect(calls.changes).toEqual([]);

        line(card, 'comment').click();
        editor(card).value = '';
        key(editor(card), 'Enter');
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'comment', expect: '<b>gate</b> & dog', value: '' }]);
        expect(line(card, 'comment').textContent).toBe('—');
    });

    test('the box stays with what was typed until Save or Cancel, whatever is done outside it', async () => {
        const { api, card, calls } = setUpEditing();
        const outside = document.getElementById('outside');
        line(card, 'comment').click();
        const box = editor(card);
        box.value = 'Gate code';

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: outside }));
        jest.advanceTimersByTime(1000);
        mouse('mouseover', document.getElementById('lunch'));
        jest.advanceTimersByTime(1000);
        mouse('mousedown', outside);
        outside.focus();
        key(outside, 'Escape');
        document.querySelector('#row button').focus();
        document.getElementById('bigCal').dispatchEvent(new Event('scroll'));
        api.hide();

        expect(card.hidden).toBe(false);
        expect(editor(card)).toBe(box);
        expect(box.value).toBe('Gate code');

        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes.map((change) => change.value)).toEqual(['Gate code']);

        // Saved: the box closes as it always did.
        mouse('mousedown', outside);
        expect(card.hidden).toBe(true);
    });

    test('Cancel ends the change, and the box then closes as usual', () => {
        const { card, calls } = setUpEditing();
        line(card, 'comment').click();
        editor(card).value = 'Gate code';
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        mouse('mousedown', button(card, 'inline-cancel'));
        button(card, 'inline-cancel').click();
        expect(editor(card)).toBeNull();
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(true);
        expect(calls.changes).toEqual([]);
    });

    test('a list open in the box stays through a click or a scroll elsewhere', () => {
        const { card } = setUpEditing();
        line(card, 'date').click();
        mouse('mousedown', document.getElementById('outside'));
        document.getElementById('bigCal').dispatchEvent(new Event('scroll'));
        expect(card.hidden).toBe(false);
        expect(title(card)).not.toBeNull();
        button(card, 'back').click();
        mouse('mousedown', document.getElementById('outside'));
        expect(card.hidden).toBe(true);
    });

    function pointer(type, target, x, y) {
        const event = new MouseEvent(type, { bubbles: true, cancelable: true, clientX: x, clientY: y });
        Object.defineProperty(event, 'pointerId', { value: 1 });
        Object.defineProperty(event, 'pointerType', { value: 'mouse' });
        target.dispatchEvent(event);
    }

    function dragHeader(card, x, y) {
        const heading = card.querySelector('.pc-hover-heading');
        card.getBoundingClientRect = () => ({ left: parseFloat(card.style.left), top: parseFloat(card.style.top) });
        pointer('pointerdown', heading, 100, 100);
        pointer('pointermove', document, 100 + x, 100 + y);
        pointer('pointerup', document, 100 + x, 100 + y);
        heading.click();
        jest.advanceTimersByTime(0);
    }

    test('dragging the header moves the box, which then stays until a click elsewhere', () => {
        const openPatient = jest.fn();
        const { card } = setUpEditing(null, { openPatient });
        const outside = document.getElementById('outside');
        const left = parseFloat(card.style.left);
        const top = parseFloat(card.style.top);
        dragHeader(card, 60, 40);
        expect(parseFloat(card.style.left)).toBe(left + 60);
        expect(parseFloat(card.style.top)).toBe(top + 40);
        expect(openPatient).not.toHaveBeenCalled();

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: outside }));
        mouse('mouseover', document.getElementById('lunch'));
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');

        mouse('mousedown', outside);
        expect(card.hidden).toBe(true);
    });

    test('a press on the name that hardly moves is still a click', () => {
        const { card } = setUpEditing();
        const left = card.style.left;
        dragHeader(card, 2, 2);
        expect(card.style.left).toBe(left);
        expect(card.hidden).toBe(true); // the name opened the chart, which closes the box
    });

    test('a box moved while typing keeps what was typed, and closes as usual after Cancel', () => {
        const { card } = setUpEditing();
        line(card, 'comment').click();
        editor(card).value = 'Gate code';
        dragHeader(card, 30, 30);
        expect(editor(card).value).toBe('Gate code');
        mouse('mousedown', button(card, 'inline-cancel'));
        button(card, 'inline-cancel').click();
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(true);
    });

    test('while a line is changed the box scrolls with its appointment', () => {
        const { card } = setUpEditing();
        const appt = document.getElementById('appt');
        const calendar = document.getElementById('bigCal');
        line(card, 'comment').click();
        const top = parseFloat(card.style.top);

        appt.getBoundingClientRect = () => ({ left: 0, top: -120 });
        calendar.dispatchEvent(new Event('scroll'));
        expect(parseFloat(card.style.top)).toBe(top - 120);

        // Something else scrolled: the appointment didn't move, nor does the box.
        calendar.dispatchEvent(new Event('scroll'));
        expect(parseFloat(card.style.top)).toBe(top - 120);
    });

    test('while a line is typed the other buttons wait, and Tab stays in the box', () => {
        const { card } = setUpEditing();
        line(card, 'comment').click();
        expect(button(card, 'edit').disabled).toBe(true);
        expect(line(card, 'date').disabled).toBe(true);

        const cancel = button(card, 'inline-cancel');
        cancel.focus();
        key(cancel, 'Tab');
        expect(card.hidden).toBe(false);
        expect(document.activeElement).toBe(editor(card));

        cancel.click();
        expect(button(card, 'edit').disabled).toBe(false);
        expect(line(card, 'date').disabled).toBe(false);
    });

    test('an unchanged comment saves nothing; a refused one keeps what was typed and says why', async () => {
        const { card, calls } = setUpEditing({ change: { saved: false, reason: 'too_long' } });
        line(card, 'comment').click();
        button(card, 'inline-save').click();
        expect(calls.changes).toEqual([]);
        expect(editor(card)).toBeNull();

        line(card, 'comment').click();
        editor(card).value = 'Very long';
        button(card, 'inline-save').click();
        await settle();
        expect(editor(card).value).toBe('Very long');
        expect(card.querySelector('.pc-hover-error').textContent).toBe('Too long.');
        expect(editor(card).getAttribute('aria-invalid')).toBe('true');
        expect(editor(card).getAttribute('aria-describedby')).toBe(card.querySelector('.pc-hover-error').id);

        button(card, 'inline-cancel').click();
        expect(line(card, 'comment').textContent).toBe('<b>gate</b> & dog');
    });

    test('a stored :text: mark is not shown to edit, but is what the save expects', async () => {
        const { api, card, calls } = setUpEditing();
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.comment = ':text:Call first';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        line(card, 'comment').click();
        expect(editor(card).value).toBe('Call first');
        button(card, 'inline-save').click();
        expect(calls.changes).toEqual([]);

        line(card, 'comment').click();
        editor(card).value = 'Call twice';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'comment', expect: ':text:Call first', value: 'Call twice' }]);
    });

    test('undo puts the old comment back', async () => {
        const { card, calls } = setUpEditing();
        line(card, 'comment').click();
        editor(card).value = 'New';
        button(card, 'inline-save').click();
        await settle();
        button(card, 'undo').click();
        await settle();
        expect(calls.changes[1]).toEqual({ eid: 60, pid: 12, field: 'comment', expect: 'New', value: '<b>gate</b> & dog', anyway: true, sure: false });
        expect(line(card, 'comment').textContent).toBe('<b>gate</b> & dog');
    });
});

describe('Editing the follow-up interval in place', () => {
    test('it is a one-line text box no longer than the column, and saves what was typed', async () => {
        const { api, card, calls } = setUpEditing();
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        expect(line(card, 'followup').textContent).toBe('—');
        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        expect(editor.maxLength).toBe(64);
        expect(editor.tagName).toBe('INPUT');
        expect(card.querySelector('.pc-hover-combo-toggle')).toBeNull();

        editor.value = ' 4 wks ';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'followup', expect: '', value: '4 wks' }]);
        expect(line(card, 'followup').textContent).toBe('4 wks');
    });

    test('reasons are changed in the same field as the dialog has, and saved in the order given', async () => {
        const { api, card, calls } = setUpEditing(null, { reasonChoices: [{ title: 'Fever', code: '386661006', group: 'General' }] });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.fields.reason = 'Cough';
        data.change.reason = 'Cough';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        const destroy = jest.fn();
        window.Sortable = { create: () => ({ destroy }) };
        line(card, 'reason').click();
        // Tab goes around the tags, not the x in each, which the keyboard can't reach.
        button(card, 'inline-cancel').focus();
        key(button(card, 'inline-cancel'), 'Tab');
        const tag = card.querySelector('.appt-reason');
        expect(document.activeElement).toBe(tag);
        tag.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }));
        expect(document.activeElement).toBe(button(card, 'inline-cancel'));
        button(card, 'inline-cancel').click();
        expect(destroy).toHaveBeenCalledTimes(1);
        delete window.Sortable;

        line(card, 'reason').click();
        card.querySelector('.appt-reasons-toggle').click();
        card.querySelector('.appt-reasons-choice').click();
        expect(card.hidden).toBe(false);
        key(card.querySelectorAll('.appt-reason')[1], 'ArrowLeft'); // without Alt, nothing moves
        card.querySelectorAll('.appt-reason')[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft', altKey: true, bubbles: true, cancelable: true }));
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'reason', expect: 'Cough', value: 'Fever; Cough' }]);
        expect(line(card, 'reason').textContent).toBe('Fever; Cough');
    });

    test("the reason's list takes the box until Back or Escape, which keep what was picked and typed", async () => {
        const choices = [{ title: 'Fever', code: '', group: '' }, { title: 'Cough', code: '', group: '' }];
        const { api, card, calls } = setUpEditing(null, { reasonChoices: choices });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.fields.reason = 'Cold';
        data.change.reason = 'Cold';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });
        const fills = () => card.classList.contains('pc-hover-choosing') && card.firstChild.classList.contains('pc-hover-panel-header');
        const openList = () => card.querySelector('.appt-reasons-toggle').click();

        Object.defineProperty(card, 'offsetHeight', { configurable: true, get: () => (card.querySelector('.pc-hover-editing') ? 400 : 300) });
        line(card, 'reason').click();
        expect(fills()).toBe(false);
        expect(card.style.height).toBe('300px');
        openList();
        expect(card.style.height).toBe('300px');
        expect(fills()).toBe(true);
        card.querySelectorAll('.appt-reasons-choice')[0].click();
        mouse('mousedown', button(card, 'inline-save')); // the list stays, so Save doesn't move away
        mouse('mousedown', document.getElementById('outside'));
        expect(fills()).toBe(true);
        button(card, 'back').click();
        expect(fills()).toBe(false);
        expect(button(card, 'back')).toBeNull();
        expect(card.style.height).toBe('300px');
        const input = card.querySelector('.appt-reasons-input');
        expect(document.activeElement).toBe(input);
        input.value = 'typed';

        openList();
        key(button(card, 'back'), 'Escape');
        expect(fills()).toBe(false);
        expect(card.querySelector('.appt-reasons-input')).toBe(input);

        openList();
        button(card, 'inline-save').click();
        expect(card.classList.contains('pc-hover-choosing')).toBe(false);
        await settle();
        expect(calls.changes.map((change) => change.value)).toEqual(['Cold; Fever; typed']);
        expect(card.style.height).toBe('');
    });

    test('its arrow opens the Appointment Follow-ups list; a choice fills the box, which still takes any text', async () => {
        const { api, card, calls } = setUpEditing(null, { followupChoices: ['2 wk', '3 mo'] });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        const toggle = card.querySelector('.pc-hover-combo-toggle');
        const menu = card.querySelector('.pc-hover-combo-menu');
        expect(menu.hidden).toBe(true);
        expect(Array.from(menu.querySelectorAll('button'), (item) => item.textContent)).toEqual(['2 wk', '3 mo']);

        toggle.click();
        expect(menu.hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        menu.querySelectorAll('button')[1].click();
        expect(menu.hidden).toBe(true);
        expect(editor.value).toBe('3 mo');
        expect(document.activeElement).toBe(editor);
        expect(calls.changes).toEqual([]);

        editor.value = 'r/s 5 wks';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes[0].value).toBe('r/s 5 wks');
    });

    test('Down opens the follow-up list, Up and Down move through it, and Escape closes only the list', () => {
        const { api, card } = setUpEditing(null, { followupChoices: ['2 wk', '3 mo'] });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        const menu = card.querySelector('.pc-hover-combo-menu');
        const items = menu.querySelectorAll('button');
        const press = (target, key) => {
            const event = new KeyboardEvent('keydown', { key: key, bubbles: true, cancelable: true });
            target.dispatchEvent(event);
            return event;
        };

        expect(press(editor, 'ArrowDown').defaultPrevented).toBe(true);
        expect(menu.hidden).toBe(false);
        expect(document.activeElement).toBe(items[0]);
        press(items[0], 'ArrowDown');
        expect(document.activeElement).toBe(items[1]);
        press(items[1], 'ArrowDown');
        expect(document.activeElement).toBe(items[0]);
        press(items[0], 'ArrowUp');
        expect(document.activeElement).toBe(items[1]);

        press(items[1], 'Escape');
        expect(menu.hidden).toBe(true);
        expect(document.activeElement).toBe(editor);
        // The editor is still open.
        expect(card.querySelector('.pc-hover-inline-input')).toBe(editor);
    });

    test('Enter in the follow-up box saves what is in it', async () => {
        const { api, card, calls } = setUpEditing(null, { followupChoices: ['2 wk', '3 mo'] });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        editor.value = '2 wk';
        const enter = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
        editor.dispatchEvent(enter);
        expect(enter.defaultPrevented).toBe(true);
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'followup', expect: '', value: '2 wk' }]);
    });

    test('a :text: at its start is its own text, kept when editing', async () => {
        const { api, card, calls } = setUpEditing();
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = ':text:4 wks';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });

        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        expect(editor.value).toBe(':text:4 wks');
        editor.value = ':text:6 wks';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'followup', expect: ':text:4 wks', value: ':text:6 wks' }]);
    });

    test('taking out only nonbreaking spaces around it is saved, and an unchanged one is not', async () => {
        const { api, card, calls } = setUpEditing();
        const element = document.getElementById('appt');
        const show = (followup) => {
            const data = JSON.parse(element.getAttribute('data-hover'));
            data.change.followup = followup;
            element.setAttribute('data-hover', JSON.stringify(data));
            api.hide();
            api.show(element, { x: 10, y: 10 });
            line(card, 'followup').click();
        };

        show('4 wks');
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([]);

        show('4 wks\u00a0');
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([]);

        show('4 wks\u00a0');
        card.querySelector('.pc-hover-inline-input').value = '4 wks';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'followup', expect: '4 wks\u00a0', value: '4 wks' }]);
    });

    test('a refused one says the follow-up is too long', async () => {
        const { api, card } = setUpEditing({ change: { saved: false, reason: 'too_long' } });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '4 wks';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });
        line(card, 'followup').click();
        card.querySelector('.pc-hover-inline-input').value = '9 wks';
        button(card, 'inline-save').click();
        await settle();
        expect(card.querySelector('.pc-hover-error').textContent).toBe('Follow-up too long.');
    });
});

describe('Changing a line', () => {
    test('a pointer that left while a save ran closes the box once it is saved', async () => {
        let finish = null;
        const { card } = setUpEditing({ change: new Promise((resolve) => { finish = resolve; }) });
        card.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(500);
        expect(card.hidden).toBe(false);

        finish({ saved: true });
        await settle();
        jest.advanceTimersByTime(200);
        expect(card.hidden).toBe(true);
    });

    test('from the keyboard, Back holds focus while the choices load', () => {
        const { card } = setUpEditing({ options: new Promise(() => {}) });
        const provider = line(card, 'provider');
        provider.focus();
        key(provider, 'Enter');
        provider.click();
        expect(document.activeElement).toBe(button(card, 'back'));
    });

    test('an undo that ends after a later save keeps that save\'s undo', async () => {
        let finishUndo = null;
        const answers = [{ saved: true }, new Promise((resolve) => { finishUndo = resolve; }), { saved: true }];
        const { api, card, calls } = setUpEditing({ change: () => answers.shift() });
        const appt = document.getElementById('appt');
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        button(card, 'undo').click();

        // While the undo runs, the box is opened again and another line saved.
        api.hide();
        api.show(appt, { x: 10, y: 10 });
        line(card, 'facility').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        expect(button(card, 'undo')).not.toBeNull();

        finishUndo({ saved: true });
        await settle();
        expect(calls.changes.map((change) => change.field)).toEqual(['provider', 'provider', 'facility']);
        button(card, 'undo').click();
        await settle();
        expect(calls.changes[3]).toEqual({ eid: 60, pid: 12, field: 'facility', expect: '8', value: '3', anyway: true, sure: false });
    });

    test('after a change made with the pointer, the box closes when the pointer leaves', async () => {
        const { card } = setUpEditing();
        card.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        expect(card.contains(document.activeElement)).toBe(true);

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(200);
        expect(card.hidden).toBe(true);
        expect(card.contains(document.activeElement)).toBe(false);
    });

    test('after a change made from the keyboard, focus in the box keeps it open', async () => {
        const { card } = setUpEditing();
        key(line(card, 'provider'), 'Enter', false);
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(200);
        expect(card.hidden).toBe(false);
    });

    test('a line opens its choices under a title, the current one checked; a pick saves and comes back', async () => {
        const { card, calls } = setUpEditing();
        line(card, 'provider').click();
        expect(title(card)).toBe('Change Provider');
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Loading...');
        await settle();

        expect(calls.options).toEqual([{ eid: 60, field: 'provider' }]);
        const choices = Array.from(card.querySelectorAll('.pc-hover-choice'));
        expect(choices.map((choice) => choice.textContent)).toEqual(['Rivera, Alex', 'Lee, Dana']);
        expect(choices[0].getAttribute('aria-pressed')).toBe('true');
        expect(document.activeElement).toBe(choices[0]);

        choices[0].click();
        expect(calls.changes).toEqual([]);

        choices[1].click();
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Saving...');
        await settle();

        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'provider', expect: '7', value: '8', anyway: false, sure: false }]);
        expect(calls.redraws).toBe(1);
        expect(title(card)).toBeNull();
        expect(line(card, 'provider').textContent).toBe('Dana Lee');
        expect(document.activeElement).toBe(line(card, 'provider'));
        expect(button(card, 'undo')).not.toBeNull();
    });

    test('the status can be changed; no status shows as a dash', async () => {
        const statuses = {
            current: '@',
            options: [
                { value: '-', label: '- None', text: '' },
                { value: '@', label: '@ Arrived', text: '@ Arrived' }
            ]
        };
        const { card, calls } = setUpEditing({ options: statuses });
        expect(line(card, 'status').textContent).toBe('@ Arrived');
        line(card, 'status').click();
        expect(title(card)).toBe('Change Status');
        await settle();
        card.querySelectorAll('.pc-hover-choice')[0].click();
        await settle();

        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'status', expect: '@', value: '-', anyway: false, sure: false }]);
        expect(line(card, 'status').textContent).toBe('—');
    });

    test('a line the box has no value for stays plain', () => {
        const card = document.createElement('div');
        const config = { labels: LABELS, text: TEXT, reschedule: () => {}, change: () => {}, options: () => {} };
        const change = { time: '13:30', provider: '7', facility: '3', category: '9' };
        hoverCard.pcBuildHoverCard(card, Object.assign({}, PATIENT, { change: change }), config);
        expect(card.querySelector('[data-field="status"]')).toBeNull();
        expect(card.querySelector('.pc-hover-status dd').textContent).toBe('@ Arrived');
    });

    test('a long list gets a search box; Enter picks the first match', async () => {
        const options = [];
        for (let i = 1; i <= 12; i++) {
            options.push({ value: String(i), label: 'Clinic ' + i, text: 'Clinic ' + i });
        }
        const { card, calls } = setUpEditing({ options: { current: '3', options: options } });
        line(card, 'facility').click();
        await settle();

        const search = card.querySelector('.pc-hover-search');
        search.value = 'clinic 1';
        search.dispatchEvent(new Event('input'));
        const visible = Array.from(card.querySelectorAll('.pc-hover-choice')).filter((choice) => !choice.hidden);
        expect(visible.map((choice) => choice.textContent)).toEqual(['Clinic 1', 'Clinic 10', 'Clinic 11', 'Clinic 12']);

        search.value = 'nowhere';
        search.dispatchEvent(new Event('input'));
        expect(card.querySelector('.pc-hover-none').hidden).toBe(false);

        search.value = 'clinic 11';
        search.dispatchEvent(new Event('input'));
        key(search, 'Enter');
        await settle();
        expect(calls.changes).toEqual([{ eid: 60, pid: 12, field: 'facility', expect: '3', value: '11', anyway: false, sure: false }]);
    });

    test('choices that can\'t be fetched, or a refused save, say why; the arrow goes back to the box', async () => {
        const refused = setUpEditing({ options: { saved: false, reason: 'changed' } });
        line(refused.card, 'category').click();
        await settle();
        expect(refused.card.querySelector('.pc-hover-error').textContent).toBe('Someone else changed it.');
        button(refused.card, 'back').click();
        expect(document.activeElement).toBe(line(refused.card, 'category'));

        const failed = setUpEditing({ change: () => Promise.reject(new Error('offline')) });
        line(failed.card, 'provider').click();
        await settle();
        failed.card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        expect(failed.card.querySelector('.pc-hover-error').textContent).toBe('Not changed.');
        expect(failed.calls.redraws).toBe(0);
    });

    test('each save answers only its own list: a first save that fails after a second began leaves the second alone', async () => {
        const finishers = [];
        const { card, calls } = setUpEditing({
            change: () => new Promise((resolve) => { finishers.push(resolve); }),
            options: { current: '3', options: [{ value: '3', label: 'Main', text: 'Main' }, { value: '4', label: 'East', text: 'East' }] }
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Saving...');

        // Back to the box while it saves, and a second change.
        button(card, 'back').click();
        line(card, 'facility').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        expect(calls.changes).toHaveLength(2);

        finishers[0]({ saved: false, reason: 'changed' });
        await settle();
        expect(card.querySelector('.pc-hover-error')).toBeNull();
        expect(card.querySelector('.pc-hover-question').textContent).toBe('Saving...');

        finishers[1]({ saved: true });
        await settle();
        expect(title(card)).toBeNull();
        expect(line(card, 'facility').textContent).toBe('East');
        expect(calls.redraws).toBe(1);
    });

    test('a warning offers to save anyway, which asks again with anyway', async () => {
        let first = true;
        const { card, calls } = setUpEditing({
            change: () => {
                const answer = first ? { saved: false, reason: 'provider_unavailable', confirm: true } : { saved: true };
                first = false;
                return answer;
            }
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        expect(card.querySelector('.pc-hover-error').textContent).toBe('Not available.');
        expect(calls.changes[0].anyway).toBe(false);
        button(card, 'anyway').click();
        await settle();

        expect(calls.changes.length).toBe(2);
        expect(calls.changes[1]).toEqual({ eid: 60, pid: 12, field: 'provider', expect: '7', value: '8', anyway: true, sure: false });
        expect(line(card, 'provider').textContent).toContain('Dana Lee');
        expect(calls.redraws).toBe(1);
    });

    test('a past block\'s new provider asks first, and a yes is sent as sure, not anyway', async () => {
        let first = true;
        const { card, calls } = setUpEditing({
            change: () => {
                const answer = first ? { saved: false, reason: 'past_block_provider', confirm: true } : { saved: true };
                first = false;
                return answer;
            }
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        button(card, 'anyway').click();
        await settle();

        expect(calls.changes[1]).toEqual({ eid: 60, pid: 12, field: 'provider', expect: '7', value: '8', anyway: false, sure: true });
        expect(calls.redraws).toBe(1);
    });

    test('a refusal that may not be overridden has no anyway button', async () => {
        const { card } = setUpEditing({ change: { saved: false, reason: 'changed' } });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        expect(button(card, 'anyway')).toBeNull();
        // Read out as it appears; focus stays on Back.
        expect(card.querySelector('.pc-hover-error').getAttribute('role')).toBe('alert');
    });

    test('a block with a patient seen on it says so', async () => {
        let pick = null;
        const { api, card } = setUpEditing({ move: { saved: false, reason: 'seen' } }, {
            text: Object.assign({}, EDIT_TEXT, {
                failed: Object.assign({}, EDIT_TEXT.failed, { seen: 'Checked in.', seen_block: 'A patient is checked in.' })
            }),
            datePicker: (container, onPick) => {
                pick = onPick;
            }
        });
        document.getElementById('block').setAttribute('data-hover', JSON.stringify(Object.assign({}, BLOCK, { reschedule: OFFER })));
        api.show(document.getElementById('block'), { x: 10, y: 10 });
        line(card, 'date').click();
        pick('2026-03-16', 'Mon 03/16/2026');
        await settle();
        expect(card.querySelector('.pc-hover-error').textContent).toBe('A patient is checked in.');
    });

    test('a block moves by its Date line: it has no Reschedule button', () => {
        const { api, card } = setUpEditing();
        document.getElementById('block').setAttribute('data-hover', JSON.stringify(Object.assign({}, BLOCK, { reschedule: OFFER })));
        api.show(document.getElementById('block'), { x: 10, y: 10 });
        expect(button(card, 'reschedule')).toBeNull();
        expect(line(card, 'date')).not.toBeNull();
        expect(button(card, 'edit').textContent).toBe('Edit Block');
        // Alone in its row, Edit Block starts at the left like the lines above it.
        expect(button(card, 'edit').classList.contains('pc-hover-btn-end')).toBe(false);
    });

    test('a patient\'s first Order # is saved, with no undo back to none', async () => {
        const places = { current: '', options: [{ value: '1', label: '1', text: '1' }, { value: '2', label: '2', text: '2' }] };
        const { api, card, calls } = setUpEditing({ options: places });
        const row = Object.assign({}, ROW, {
            fields: Object.assign({}, ROW.fields, { order: '' }),
            reschedule: Object.assign({}, OFFER, { eid: 61 }),
            change: { order: '', time: '', provider: '7', facility: '3' }
        });
        document.getElementById('row').setAttribute('data-hover', JSON.stringify(row));
        api.show(document.getElementById('row'), { x: 10, y: 10 });
        expect(line(card, 'order').textContent).toBe('—');
        line(card, 'order').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        expect(calls.changes).toEqual([{ eid: 61, pid: 542, field: 'order', expect: '', value: '2', anyway: false, sure: false }]);
        expect(line(card, 'order').textContent).toBe('2');
        expect(button(card, 'undo')).toBeNull();
    });

    test('a Visit List patient\'s Stop # can be cleared, and an empty one shows a dash', async () => {
        const stops = {
            current: '2',
            options: [
                { value: '', label: 'None', text: '' },
                { value: '1', label: '1', text: '1' },
                { value: '2', label: '2', text: '2' }
            ]
        };
        const { api, card, calls } = setUpEditing({ options: stops });
        const row = Object.assign({}, ROW, {
            fields: Object.assign({}, ROW.fields, { stop: '2' }),
            reschedule: Object.assign({}, OFFER, { eid: 61 }),
            change: { order: '1', stop: '2', time: '', provider: '7', facility: '3' }
        });
        document.getElementById('row').setAttribute('data-hover', JSON.stringify(row));
        api.show(document.getElementById('row'), { x: 10, y: 10 });
        expect(button(card, 'edit').classList.contains('pc-hover-btn-end')).toBe(true);
        line(card, 'stop').click();
        await settle();
        expect(calls.options).toEqual([{ eid: 61, field: 'stop' }]);
        card.querySelectorAll('.pc-hover-choice')[0].click();
        await settle();

        expect(calls.changes).toEqual([{ eid: 61, pid: 542, field: 'stop', expect: '2', value: '', anyway: false, sure: false }]);
        expect(line(card, 'stop').textContent).toBe('—');
    });

    test('a Visit List patient\'s Order # opens its places and saves the one picked', async () => {
        const places = {
            current: '1',
            options: [
                { value: '1', label: '1', text: '1' },
                { value: '2', label: '2', text: '2' },
                { value: '3', label: '3', text: '3' }
            ]
        };
        const { api, card, calls } = setUpEditing({ options: places });
        const row = Object.assign({}, ROW, { reschedule: Object.assign({}, OFFER, { eid: 61 }), change: { order: '1', time: '', provider: '7', facility: '3' } });
        document.getElementById('row').setAttribute('data-hover', JSON.stringify(row));
        api.show(document.getElementById('row'), { x: 10, y: 10 });
        expect(line(card, 'order').textContent).toBe('1');
        line(card, 'order').click();
        await settle();
        expect(calls.options).toEqual([{ eid: 61, field: 'order' }]);
        card.querySelectorAll('.pc-hover-choice')[2].click();
        await settle();

        expect(calls.changes).toEqual([{ eid: 61, pid: 542, field: 'order', expect: '1', value: '3', anyway: false, sure: false }]);
        expect(line(card, 'order').textContent).toBe('3');
    });

    test('the date line opens the date picker and saves the picked date without asking', async () => {
        let pick = null;
        const { card, calls } = setUpEditing({}, {
            datePicker: (container, onPick) => {
                pick = onPick;
            }
        });
        line(card, 'date').click();
        expect(title(card)).toBe('Change Date');
        pick('2026-03-12', 'Thu 03/12/2026');
        await settle();

        expect(calls.moves).toEqual([{ eid: 60, from: '2026-03-09', to: '2026-03-12', anyway: false, sure: false }]);
        expect(line(card, 'date').textContent).toBe('Thu 03/12/2026');
        // The intervals were counted from the old date; only Other date is left until the calendar redraws.
        button(card, 'reschedule').click();
        expect(Array.from(card.querySelectorAll('.pc-hover-choice')).map((choice) => choice.textContent)).toEqual(['Other date']);
    });

    test("a yes to a past block's question is sure, and a later warning still asks before anyway", async () => {
        let pick = null;
        const answers = [
            { saved: false, reason: 'past_block', confirm: true },
            { saved: false, reason: 'holiday', confirm: true },
            { saved: true }
        ];
        const { card, calls } = setUpEditing({ move: () => answers.shift() }, {
            datePicker: (container, onPick) => {
                pick = onPick;
            }
        });
        line(card, 'date').click();
        pick('2026-03-12', 'Thu 03/12/2026');
        await settle();
        button(card, 'anyway').click();
        await settle();
        button(card, 'anyway').click();
        await settle();

        expect(calls.moves.map((move) => [move.anyway, move.sure])).toEqual([[false, false], [false, true], [true, true]]);
        expect(line(card, 'date').textContent).toBe('Thu 03/12/2026');
    });
});

describe('Undo', () => {
    test('puts back the last line changed, then is gone', async () => {
        const { card, calls } = setUpEditing();
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        button(card, 'undo').click();
        await settle();
        expect(calls.changes[1]).toEqual({ eid: 60, pid: 12, field: 'provider', expect: '8', value: '7', anyway: true, sure: false });
        expect(line(card, 'provider').textContent).toBe('—');
        expect(button(card, 'undo')).toBeNull();
        expect(calls.redraws).toBe(2);
    });

    test('puts back a move', async () => {
        const { card, calls } = setUpEditing();
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();
        await settle();

        // The move cleared its status ('@'), which undo doesn't put back.
        expect(button(card, 'undo').title).toBe('Undo the move (the status is not put back)');
        button(card, 'undo').click();
        await settle();
        expect(calls.moves[1]).toEqual({ eid: 60, from: '2026-03-16', to: '2026-03-09', anyway: true, sure: false });
        expect(button(card, 'undo')).toBeNull();
    });

    test('asks before a move back off a date that has passed, and then is sure', async () => {
        const answers = [{ saved: true }, { saved: false, reason: 'past_block', confirm: true }, { saved: true }];
        const { card, calls } = setUpEditing({ move: () => answers.shift() });
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();
        await settle();

        button(card, 'undo').click();
        await settle();
        button(card, 'anyway').click();
        await settle();

        expect(calls.moves.slice(1).map((move) => [move.anyway, move.sure])).toEqual([[true, false], [true, true]]);
        expect(button(card, 'undo')).toBeNull();
    });

    test('a line change is undone without that warning', async () => {
        const { card } = setUpEditing();
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        expect(button(card, 'undo').title).toBe('Undo last change');
    });

    test('belongs to the appointment changed: another box has none, its own box keeps it', async () => {
        const { api, card } = setUpEditing();
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        api.show(document.getElementById('lunch'), { x: 10, y: 10 });
        expect(button(card, 'undo')).toBeNull();
        api.show(document.getElementById('appt'), { x: 10, y: 10 });
        expect(button(card, 'undo')).not.toBeNull();
    });

    test('a refused undo says why and keeps undo', async () => {
        const { card, calls } = setUpEditing({ change: (change) => (change.value === '7' ? { saved: false, reason: 'changed' } : { saved: true }) });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        button(card, 'undo').click();
        await settle();
        expect(card.querySelector('.pc-hover-error').textContent).toBe('Someone else changed it.');
        button(card, 'back').click();
        expect(button(card, 'undo')).not.toBeNull();
        expect(calls.changes).toHaveLength(2);
    });
});

describe('After the calendar redraws', () => {
    test('the box stays where it is, on the redrawn appointment, with the calendar\'s own values', async () => {
        let redraw = null;
        const { card } = setUpEditing({}, {
            changed: () => new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                const data = Object.assign({}, PATIENT, { fields: Object.assign({}, PATIENT.fields, { provider: 'Dana Lee (redrawn)' }) });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        expect(line(card, 'provider').textContent).toBe('Dana Lee');
        card.style.top = '123px';

        redraw();
        await settle();
        expect(line(card, 'provider').textContent).toBe('Dana Lee (redrawn)');
        expect(document.activeElement).toBe(line(card, 'provider'));
        expect(card.style.top).toBe('123px');
        expect(button(card, 'undo')).not.toBeNull();

        // The redrawn element is the box's element now: the pointer back on it keeps the box.
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('appt-new') }));
        jest.advanceTimersByTime(500);
        expect(card.hidden).toBe(false);
    });

    test('a list open during the redraw goes back to the calendar\'s own values', async () => {
        let redraw = null;
        const { card } = setUpEditing({}, {
            changed: () => new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                const data = Object.assign({}, PATIENT, { fields: Object.assign({}, PATIENT.fields, { provider: 'Dana Lee (redrawn)' }) });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        line(card, 'facility').click();
        await settle();

        redraw();
        await settle();
        expect(line(card, 'provider')).toBeNull(); // the list is still open
        button(card, 'back').click();
        expect(line(card, 'provider').textContent).toBe('Dana Lee (redrawn)');
    });

    test('a box opened from the keyboard goes back to the calendar on Escape when its appointment left it', async () => {
        const { api, card } = setUp({
            reschedule: () => Promise.resolve({ saved: true }),
            changed: () => {
                document.getElementById('appt').remove(); // moved to a date the grid doesn't show
            }
        });
        const link = document.querySelector('#appt .link_title');
        link.focus();
        api.show(document.getElementById('appt'), null, link);
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();
        await settle();

        key(card.querySelector('button'), 'Escape');
        expect(card.hidden).toBe(true);
        expect(document.activeElement).toBe(document.getElementById('lunch'));
    });

    test('a move off the calendar shows the status it cleared, and edit opens the saved date', async () => {
        const edits = [];
        const { card } = setUpEditing({}, {
            changed: () => {
                document.getElementById('appt').remove(); // moved to a date the grid doesn't show
            },
            edit: (element, how) => edits.push([element.id, how])
        });
        expect(line(card, 'status').textContent).toBe('@ Arrived');
        button(card, 'reschedule').click();
        card.querySelector('[data-date="2026-03-16"]').click();
        button(card, 'rs-move').click();
        await settle();
        expect(line(card, 'status').textContent).toBe('—');
        // Undo puts the date back, not the status.
        expect(button(card, 'undo').title).toBe('Undo the move (the status is not put back)');

        button(card, 'edit').click();
        expect(edits).toEqual([['appt', { moved: true }]]);
    });

    test('edit on an appointment still on the calendar opens its own date', () => {
        const edits = [];
        const { card } = setUpEditing({}, { edit: (element, how) => edits.push([element.id, how]) });
        button(card, 'edit').click();
        expect(edits).toEqual([['appt', { moved: false }]]);
    });

    test('a list open during a redraw saves against the value the user saw', async () => {
        let redraw = null;
        const statuses = {
            current: '@',
            options: [
                { value: '-', label: '- None', text: '' },
                { value: '@', label: '@ Arrived', text: '@ Arrived' },
                { value: 'x', label: 'x Canceled', text: 'x Canceled' }
            ]
        };
        const { card, calls } = setUpEditing({ options: (line) => (line.field === 'status' ? statuses : PROVIDERS) }, {
            changed: () => new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                // Someone else checked the patient out meanwhile.
                const data = Object.assign({}, PATIENT, {
                    fields: Object.assign({}, PATIENT.fields, { status: 'x Canceled' }),
                    change: Object.assign({}, PATIENT.change, { status: 'x' })
                });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        line(card, 'status').click();
        await settle();

        redraw();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[0].click();
        await settle();
        expect(calls.changes[1]).toEqual({ eid: 60, pid: 12, field: 'status', expect: '@', value: '-', anyway: false, sure: false });

        // Undo puts back the status the user saw, with its own text, not the redrawn one's.
        button(card, 'undo').click();
        await settle();
        expect(calls.changes[2]).toEqual({ eid: 60, pid: 12, field: 'status', expect: '-', value: '@', anyway: true, sure: false });
        expect(line(card, 'status').textContent).toBe('@ Arrived');
    });

    test('a comment editor open during a redraw saves against the comment the user saw', async () => {
        let redraw = null;
        const { card, calls } = setUpEditing({}, {
            changed: () => new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                const data = Object.assign({}, PATIENT, { change: Object.assign({}, PATIENT.change, { comment: 'changed elsewhere' }) });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        line(card, 'comment').click();

        redraw();
        await settle();
        const input = card.querySelector('.pc-hover-inline-input');
        input.value = 'new note';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes[1].expect).toBe('<b>gate</b> & dog');
    });

    test('an editor open during a redraw saves for the patient it showed, not the one redrawn', async () => {
        let redraw = null;
        const { card, calls } = setUpEditing({}, {
            changed: () => new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                // Someone else gave the appointment to another patient meanwhile.
                const data = Object.assign({}, PATIENT, { pid: 99 });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        line(card, 'comment').click();

        redraw();
        await settle();
        card.querySelector('.pc-hover-inline-input').value = 'new note';
        button(card, 'inline-save').click();
        await settle();
        expect(calls.changes[1].pid).toBe(PATIENT.pid);
    });

    test('a save that lands after a redraw gave the box another patient does not show its value there', async () => {
        let redraw = null;
        let answer = null;
        const { card, calls } = setUpEditing({}, {
            change: (line) => {
                calls.changes.push(line);
                // The provider saves at once; the comment's answer comes after the redraw.
                return line.field === 'comment' ? new Promise((resolve) => { answer = resolve; }) : Promise.resolve({ saved: true });
            },
            changed: () => redraw ? undefined : new Promise((resolve) => { redraw = resolve; }).then(() => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.id = 'appt-new';
                // Someone else gave the appointment to another patient meanwhile.
                const data = Object.assign({}, PATIENT, { pid: 99 });
                fresh.setAttribute('data-hover', JSON.stringify(data));
                document.getElementById('appt').replaceWith(fresh);
            })
        });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        line(card, 'comment').click();
        card.querySelector('.pc-hover-inline-input').value = 'new note';
        button(card, 'inline-save').click();
        await settle();

        redraw();
        await settle();
        answer({ saved: true });
        await settle();
        expect(calls.changes[1].pid).toBe(PATIENT.pid);
        expect(card.textContent).not.toContain('new note');
    });

    test('keys an input method is composing with stay in the follow-up box', () => {
        const { api, card } = setUpEditing(null, { followupChoices: ['2 wk', '3 mo'] });
        const element = document.getElementById('appt');
        const data = JSON.parse(element.getAttribute('data-hover'));
        data.change.followup = '';
        element.setAttribute('data-hover', JSON.stringify(data));
        api.hide();
        api.show(element, { x: 10, y: 10 });
        line(card, 'followup').click();
        const editor = card.querySelector('.pc-hover-inline-input');
        const menu = card.querySelector('.pc-hover-combo-menu');
        for (const key of ['ArrowDown', 'Escape', 'Enter']) {
            const event = new KeyboardEvent('keydown', { key: key, bubbles: true, cancelable: true, isComposing: true });
            editor.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }
        expect(menu.hidden).toBe(true);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-inline-input')).toBe(editor);
    });

    test('a box opened from the keyboard goes back to the redrawn appointment on Escape', async () => {
        const { api, card } = setUp({
            change: () => Promise.resolve({ saved: true }),
            options: () => Promise.resolve(PROVIDERS),
            changed: () => {
                const fresh = document.createElement('div');
                fresh.className = 'event';
                fresh.innerHTML = '<a class="link_title" id="link-new" href="#">Park, Sam</a>';
                fresh.setAttribute('data-hover', JSON.stringify(PATIENT));
                document.getElementById('appt').replaceWith(fresh);
            }
        });
        const link = document.querySelector('#appt .link_title');
        link.focus();
        api.show(document.getElementById('appt'), null, link);
        key(line(card, 'provider'), 'Enter');
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();

        const fresh = document.getElementById('link-new');
        expect(fresh.getAttribute('aria-describedby')).toBe(card.id);
        key(line(card, 'provider'), 'Escape');
        expect(card.hidden).toBe(true);
        expect(document.activeElement).toBe(fresh);
    });

    test('each redraw relinks the open box, whichever save it followed', async () => {
        // Save B, close its box, then open A from the keyboard and save it. A's redraw ends
        // first; B's then replaces that grid. Escape goes to A's link in the latest grid.
        let finishB = null;
        const redraws = [];
        let saves = 0;
        const { api, card } = setUp({
            change: () => {
                saves += 1;
                return saves === 1 ? new Promise((resolve) => { finishB = resolve; }) : Promise.resolve({ saved: true });
            },
            options: () => Promise.resolve(PROVIDERS),
            changed: () => new Promise((resolve) => { redraws.push(resolve); })
        });
        const other = Object.assign({}, PATIENT, { heading: 'Kerr, Lee', reschedule: Object.assign({}, OFFER, { eid: 61 }) });
        document.getElementById('row').setAttribute('data-hover', JSON.stringify(other));
        api.show(document.getElementById('row'), { x: 10, y: 10 });
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        key(card, 'Escape');

        const link = document.querySelector('#appt .link_title');
        link.focus();
        api.show(document.getElementById('appt'), null, link);
        line(card, 'provider').click();
        await settle();
        card.querySelectorAll('.pc-hover-choice')[1].click();
        await settle();
        finishB({ saved: true });
        await settle();
        expect(redraws.length).toBe(2);

        const redraw = (id) => {
            const fresh = document.createElement('div');
            fresh.className = 'event';
            fresh.id = 'appt-' + id;
            fresh.innerHTML = '<a class="link_title" id="link-' + id + '" href="#">Park, Sam</a>';
            fresh.setAttribute('data-hover', JSON.stringify(PATIENT));
            document.querySelector('[id^="appt"]').replaceWith(fresh);
        };
        redraw(1);
        redraws[0]();
        await settle();
        redraw(2);
        redraws[1]();
        await settle();

        key(line(card, 'provider'), 'Escape');
        expect(card.hidden).toBe(true);
        expect(document.activeElement).toBe(document.getElementById('link-2'));
    });

    test('adopt sets up redrawn elements as the first ones were', () => {
        const { api } = setUp();
        const fresh = document.createElement('div');
        fresh.innerHTML = '<div class="event" id="new" title="tip" data-hover="' + attr(BLOCK) + '">x</div>';
        document.getElementById('bigCal').appendChild(fresh);
        api.adopt(fresh);
        expect(document.getElementById('new').hasAttribute('title')).toBe(false);
        expect(document.getElementById('new').getAttribute('tabindex')).toBe('0');
    });
});

// A pointer event as a phone sends it (jsdom has no PointerEvent).
function pointer(type, target, pointerType, at) {
    const event = new MouseEvent(type, Object.assign({ bubbles: true, cancelable: true, clientX: 50, clientY: 60 }, at || {}));
    Object.defineProperty(event, 'pointerType', { value: pointerType });
    Object.defineProperty(event, 'pointerId', { value: pointerType === 'mouse' ? 1 : 2 });
    target.dispatchEvent(event);
}

// A tap as a phone sends it: pointer events, then the mouse events a browser makes from them,
// focus on what can take it, and the click. Returns the click. moveTo: where the finger lifts.
function tap(target, moveTo) {
    pointer('pointerdown', target, 'touch');
    pointer('pointerup', target, 'touch', moveTo);
    if (moveTo) {
        return null; // a swipe: the browser scrolls and makes no click
    }
    mouse('mouseover', target);
    mouse('mousedown', target);
    if (target.matches('a[href], button, [tabindex]')) {
        target.focus();
    }
    mouse('mouseup', target);
    const click = new MouseEvent('click', { bubbles: true, cancelable: true, clientX: 50, clientY: 60 });
    target.dispatchEvent(click);
    return click;
}

describe('Touch', () => {
    test('a tap opens the box at once and holds back what the tap would have done', () => {
        const { card } = setUp();
        const link = document.querySelector('#appt .link_title');
        const followed = jest.fn();
        link.addEventListener('click', followed);

        const click = tap(link);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
        expect(click.defaultPrevented).toBe(true);
        expect(followed).not.toHaveBeenCalled();
        // Opened by the tap, not by the focus the tap gave the link.
        expect(link.getAttribute('aria-describedby')).toBeNull();
    });

    test('a second tap on it does what a tap always did, and the box stays', () => {
        const { card } = setUp();
        const link = document.querySelector('#appt .link_title');
        const followed = jest.fn();
        link.addEventListener('click', followed);
        tap(link);

        const click = tap(link);
        expect(click.defaultPrevented).toBe(false);
        expect(followed).toHaveBeenCalledTimes(1);
        expect(card.hidden).toBe(false);
    });

    test('a tap on another element opens its box; a tap elsewhere closes it', () => {
        const { card } = setUp();
        tap(document.getElementById('appt'));
        tap(document.getElementById('lunch'));
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Lunch');

        tap(document.getElementById('outside'));
        expect(card.hidden).toBe(true);
    });

    test('a swipe or a finger the browser takes to scroll opens nothing', () => {
        const { card } = setUp();
        tap(document.getElementById('appt'), { clientX: 50, clientY: 120 });
        expect(card.hidden).toBe(true);

        const appt = document.getElementById('appt');
        pointer('pointerdown', appt, 'touch');
        pointer('pointercancel', appt, 'touch');
        pointer('pointerup', appt, 'touch');
        expect(card.hidden).toBe(true);
    });

    test('a finger that moves away and comes back before lifting is not a tap', () => {
        const { card } = setUp();
        const appt = document.getElementById('appt');
        pointer('pointerdown', appt, 'pen');
        pointer('pointermove', appt, 'pen', { clientX: 100, clientY: 60 });
        pointer('pointermove', appt, 'pen', { clientX: 50, clientY: 60 });
        pointer('pointerup', appt, 'pen');
        expect(card.hidden).toBe(true);

        // A finger that stays within the tap's reach still taps.
        pointer('pointerdown', appt, 'touch');
        pointer('pointermove', appt, 'touch', { clientX: 55, clientY: 64 });
        pointer('pointerup', appt, 'touch', { clientX: 55, clientY: 64 });
        expect(card.hidden).toBe(false);
    });

    test('the box stays open, with no hover timer, until something else is tapped', () => {
        const { card } = setUp();
        tap(document.getElementById('appt'));
        // The mouse events a tap makes elsewhere don't start the hover timer or close the box.
        mouse('mouseout', document.getElementById('appt'), document.getElementById('lunch'));
        mouse('mouseover', document.getElementById('lunch'));
        card.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.getElementById('outside') }));
        jest.advanceTimersByTime(1000);
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
    });

    test('the box\'s own buttons work by tap', () => {
        const { card, calls } = setUp();
        tap(document.getElementById('appt'));
        tap(card.querySelector('[data-pc-hover-action="edit"]'));
        expect(calls).toEqual([['edit', 'appt']]);
    });

    test('the + of a Visit List adds a patient on the first tap', () => {
        const { card } = setUp();
        const add = document.querySelector('#block .visit-list-add');
        const added = jest.fn();
        add.addEventListener('click', added);
        const click = tap(add);
        expect(click.defaultPrevented).toBe(false);
        expect(added).toHaveBeenCalledTimes(1);
        expect(card.hidden).toBe(true);
    });

    test('a mouse or the keyboard back in use opens the box as before', () => {
        const { card } = setUp();
        tap(document.getElementById('appt'));
        tap(document.getElementById('outside'));

        // As a browser sends a mouse arriving on an element: pointerover before mouseover.
        pointer('pointerover', document.getElementById('lunch'), 'mouse');
        mouse('mouseover', document.getElementById('lunch'));
        jest.advanceTimersByTime(300);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Lunch');

        tap(document.getElementById('outside'));
        const link = document.querySelector('#appt .link_title');
        key(document.body, 'Tab');
        link.focus();
        expect(card.hidden).toBe(false);
        expect(card.querySelector('.pc-hover-heading').textContent).toBe('Park, Sam');
    });
});
