/**
 * @jest-environment jsdom
 */

/**
 * Calendar drag and drop (library/js/calendarDragDrop.js): what can be dragged, where a drop
 * would put it, the request it makes and the one that undoes it, and the drag itself: started
 * by a mouse moving or a finger resting, cancelled by Escape, saved on the drop, with a message
 * offering Undo and a question before a drop the calendar would ask about.
 *
 * jsdom has no layout, so each test gives the grid its boxes and says what is under a point.
 *
 * Run with: npm run test:js -- tests/js/calendar-drag-drop.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const dragDrop = new Function(
    fs.readFileSync(path.resolve(__dirname, '../../library/js/calendarDragDrop.js'), 'utf8') +
    '\nreturn { pcDragYmd, pcDragTimeLabel, pcDragSource, pcDragTarget, pcDragRequests, pcDragAsks, pcDragIsHome, pcSetUpDragDrop };'
)();

const APPOINTMENT = {
    kind: 'patient', heading: 'Park, Sam', pid: 12, gid: 0, fields: {},
    reschedule: { eid: 60, from: '2026-12-11', options: [] },
    change: { time: '08:30', provider: '10', facility: '3', category: '5', status: '-', comment: '', duration: '3600' }
};
const BLOCK = {
    kind: 'block', heading: 'Home Visits', pid: 0, gid: 0, fields: {},
    reschedule: { eid: 80, from: '2026-12-11', options: [] },
    change: { time: '08:00', provider: '11', facility: '3' }
};
function row(eid, order) {
    return {
        kind: 'patient', heading: 'Patient ' + order, pid: eid, gid: 0, fields: {},
        reschedule: { eid: eid, from: '2026-12-11', options: [] },
        change: { time: '', provider: '11', facility: '3', category: '5', status: '-', comment: '', duration: '0', order: String(order) }
    };
}

function attr(data) {
    return JSON.stringify(data).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
}

// Each test sets up on its own document, so no test sees another's listeners.
let doc;
let boxes;

// Gives an element a box (and client rects, so it counts as shown).
function place(element, top, left, height, width) {
    boxes.push({ element, top, left, height, width });
    element.getBoundingClientRect = () => ({ top, left, height, width, bottom: top + height, right: left + width });
    element.getClientRects = () => [element.getBoundingClientRect()];
}

// The deepest element whose box holds the point, as a browser would find it.
function elementFromPoint(x, y) {
    let found = null;
    boxes.forEach((box) => {
        if (x >= box.left && x < box.left + box.width && y >= box.top && y < box.top + box.height) {
            if (!found || found.contains(box.element)) {
                found = box.element;
            }
        }
    });
    return found;
}

const TIMES = ['08:00', '08:15', '08:30', '08:45', '09:00', '09:15', '09:30', '09:45'];

// A day grid: a times column, Kim Bell (10) with an appointment at 08:30, Dana Lee (12), and
// Jordan Park (11) with a Visit List block of three patients. Columns start at y 100; a slot
// is 20px.
function grid(appointment) {
    doc = document.implementation.createHTMLDocument('calendar');
    doc.body.innerHTML =
        '<table><tr>' +
        '<td id="times"><table>' + TIMES.map((t) => '<tr><td class="timeslot" data-time="' + t + '">' + t.replace(/^0/, '') + '</td></tr>').join('') + '</table></td>' +
        '<td class="schedule" id="kim" date="20261211" provider="10" title="Kim Bell"><div class="calendar_day" id="kimDay">' +
        '  <div class="event" id="appt" data-hover="' + attr(appointment || APPOINTMENT) + '"><a id="apptLink" href="#">Park, Sam</a></div></div></td>' +
        '<td class="schedule" id="dana" date="20261211" provider="12" title="Dana Lee"><div class="calendar_day" id="danaDay"></div></td>' +
        '<td class="schedule" id="jordan" date="20261211" provider="11" title="Jordan Park"><div class="calendar_day" id="jordanDay">' +
        '  <div class="event event_visit_list" id="block" data-hover="' + attr(BLOCK) + '">' +
        '    <div class="visit-list-header" id="header"><button type="button" class="visit-list-title">Home Visits</button>' +
        '      <button type="button" class="visit-list-add" id="add" data-date="20261211" data-provider="11" data-hour="8" data-minute="0">+</button></div>' +
        '    <ol class="visit-list-entries">' +
        [[81, 1], [82, 2], [83, 3]].map(([eid, order]) => '<li class="visit-list-entry" id="r' + order + '" data-hover="' + attr(row(eid, order)) + '">#' + order + '</li>').join('') +
        '    </ol></div></div></td>' +
        '</tr></table>';
    boxes = [];
    const $ = (id) => doc.getElementById(id);
    place($('kim'), 80, 100, 300, 100);
    place($('kimDay'), 100, 100, 160, 100);
    place($('appt'), 140, 100, 20, 100);
    place($('dana'), 80, 200, 300, 100);
    place($('danaDay'), 100, 200, 160, 100);
    place($('jordan'), 80, 300, 300, 100);
    place($('jordanDay'), 100, 300, 160, 100);
    place($('block'), 100, 300, 160, 100);
    place($('header'), 100, 300, 20, 100);
    place($('r1'), 120, 300, 20, 100);
    place($('r2'), 140, 300, 20, 100);
    place($('r3'), 160, 300, 20, 100);
    doc.elementFromPoint = elementFromPoint;
    return $;
}

// A pointer event (jsdom has no PointerEvent).
function pointer(type, target, x, y, pointerType) {
    const event = new MouseEvent(type, { bubbles: true, cancelable: true, clientX: x, clientY: y, button: 0, buttons: 1 });
    Object.defineProperty(event, 'pointerType', { value: pointerType || 'mouse' });
    Object.defineProperty(event, 'pointerId', { value: pointerType === 'touch' ? 2 : 1 });
    Object.defineProperty(event, 'isPrimary', { value: true });
    target.dispatchEvent(event);
    return event;
}

// A mouse drag from an element's point to another point, let go there.
function drag(element, from, to, setUp) {
    pointer('pointerdown', element, from[0], from[1]);
    // The button is held a moment before the mouse moves.
    jest.advanceTimersByTime(150);
    pointer('pointermove', doc, from[0] + 6, from[1] + 6);
    pointer('pointermove', doc, to[0], to[1]);
    if (setUp && setUp.before) {
        setUp.before();
    }
    pointer('pointerup', doc, to[0], to[1]);
    // The click that ends it has passed.
    jest.advanceTimersByTime(1);
}

async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

function setUp(answers, confirm) {
    const calls = [];
    const queue = (answers || []).slice();
    const answer = () => Promise.resolve(queue.length ? queue.shift() : { saved: true });
    const api = dragDrop.pcSetUpDragDrop(doc, {
        view: 'day',
        slotHeight: 20,
        confirm: confirm || 'never',
        twelveHour: true,
        move: (request) => { calls.push(['move', request]); return answer(); },
        reschedule: (request) => { calls.push(['reschedule', request]); return answer(); },
        moved: () => { calls.push(['moved']); },
        hideHover: () => { calls.push(['hideHover']); },
        text: { failed: { changed: 'Someone else changed it.', slot_taken: 'The slot is taken, use it anyway?' } }
    });
    return { api, calls };
}

function toast() {
    return doc.querySelector('.pc-drag-toast');
}

function toastButton(label) {
    return Array.from(doc.querySelectorAll('.pc-drag-toast button')).find((b) => b.textContent === label);
}

beforeEach(() => {
    jest.useFakeTimers();
});

afterEach(() => {
    jest.useRealTimers();
});

describe('pcDragAsks', () => {
    test('never, always, or when the date or provider changes', () => {
        const source = { data: APPOINTMENT };
        const sameDay = { type: 'grid', date: '2026-12-11', provider: '10' };
        const otherProvider = { type: 'grid', date: '2026-12-11', provider: '12' };
        const otherDay = { type: 'day', date: '2026-12-12' };
        expect(dragDrop.pcDragAsks('never', source, otherDay)).toBe(false);
        expect(dragDrop.pcDragAsks('always', source, sameDay)).toBe(true);
        expect(dragDrop.pcDragAsks('date_or_provider', source, sameDay)).toBe(false);
        expect(dragDrop.pcDragAsks('date_or_provider', source, otherProvider)).toBe(true);
        expect(dragDrop.pcDragAsks('date_or_provider', source, otherDay)).toBe(true);
        expect(dragDrop.pcDragAsks(undefined, source, otherProvider)).toBe(true);
    });
});

describe('pcDragTimeLabel', () => {
    test('a time as the hover box shows it, with am or pm in 12-hour times', () => {
        expect(dragDrop.pcDragTimeLabel('09:15', true)).toBe('9:15am');
        expect(dragDrop.pcDragTimeLabel('00:05', true)).toBe('12:05am');
        expect(dragDrop.pcDragTimeLabel('12:00', true)).toBe('12:00pm');
        expect(dragDrop.pcDragTimeLabel('16:45', true)).toBe('4:45pm');
        expect(dragDrop.pcDragTimeLabel('9:15', false)).toBe('09:15');
        expect(dragDrop.pcDragTimeLabel('', true)).toBe('');
    });
});

describe('pcDragYmd', () => {
    test('turns the grid\'s Ymd into Y-m-d and leaves Y-m-d alone', () => {
        expect(dragDrop.pcDragYmd('20261211')).toBe('2026-12-11');
        expect(dragDrop.pcDragYmd('2026-12-11')).toBe('2026-12-11');
        expect(dragDrop.pcDragYmd(null)).toBe('');
    });
});

describe('pcDragSource', () => {
    test('a patient\'s appointment, a Visit List patient, and a block by its header', () => {
        const $ = grid();
        expect(dragDrop.pcDragSource($('apptLink'), 'day').kind).toBe('appointment');
        const source = dragDrop.pcDragSource($('r2'), 'day');
        expect(source.kind).toBe('row');
        expect(source.block).toBe($('block'));
        expect(dragDrop.pcDragSource($('header'), 'day').kind).toBe('block');
    });

    test('not the + of a list, nor what the box can\'t move', () => {
        const $ = grid();
        expect(dragDrop.pcDragSource($('add'), 'day')).toBeNull();
        expect(dragDrop.pcDragSource($('times'), 'day')).toBeNull();
        const repeating = Object.assign({}, APPOINTMENT);
        delete repeating.reschedule;
        $('appt').setAttribute('data-hover', JSON.stringify(repeating));
        expect(dragDrop.pcDragSource($('appt'), 'day')).toBeNull();
        $('appt').setAttribute('data-hover', '{broken');
        expect(dragDrop.pcDragSource($('appt'), 'day')).toBeNull();
    });

    test('an all-day appointment only in the month view, where only its day changes', () => {
        const $ = grid(Object.assign({}, APPOINTMENT, { change: Object.assign({}, APPOINTMENT.change, { time: '' }) }));
        expect(dragDrop.pcDragSource($('appt'), 'day')).toBeNull();
        expect(dragDrop.pcDragSource($('appt'), 'month').kind).toBe('appointment');
    });
});

describe('pcDragTarget', () => {
    test('a slot of the grid, keeping where on the appointment it was taken', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('appt'), 'day');
        const target = dragDrop.pcDragTarget(doc, source, 'day', 250, 200, 5, 20, {});
        expect(target).toMatchObject({ type: 'grid', date: '2026-12-11', time: '09:15', provider: '12', slot: 5, slots: 1, label: '09:15, Dana Lee' });
        expect(dragDrop.pcDragTarget(doc, source, 'day', 250, 200, 5, 20, {}, true).label).toBe('9:15am, Dana Lee');
    });

    test('a place on a list: before the row whose upper half is under the pointer, or last', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('appt'), 'day');
        const target = dragDrop.pcDragTarget(doc, source, 'day', 350, 143, 0, 20, {});
        expect(target.block).toBe($('block'));
        expect(target.before).toBe($('r2'));
        expect([target.type, target.date, target.time, target.provider, target.position, target.label])
            .toEqual(['list', '2026-12-11', '08:00', '11', 2, 'Home Visits, #2']);
        const last = dragDrop.pcDragTarget(doc, source, 'day', 350, 175, 0, 20, {});
        expect(last.position).toBe(4);
        expect(last.before).toBeNull();
        expect(last.after).toBe($('r3'));
    });

    test('a patient\'s own row doesn\'t count when it moves on its list', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('r1'), 'day');
        const target = dragDrop.pcDragTarget(doc, source, 'day', 350, 175, 0, 20, {});
        expect(target.position).toBe(3);
        expect(target.after).toBe($('r3'));
    });

    test('a block goes on the grid, never on a list, and keeps its length', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('header'), 'day');
        expect(dragDrop.pcDragTarget(doc, source, 'day', 350, 145, 5, 20, {})).toMatchObject({ type: 'grid', provider: '11', time: '08:30', slots: 8 });
    });

    test('nowhere on a closed day, or off the grid', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('appt'), 'day');
        $('dana').setAttribute('data-holiday', '1');
        expect(dragDrop.pcDragTarget(doc, source, 'day', 250, 200, 5, 20, {})).toBeNull();
        expect(dragDrop.pcDragTarget(doc, source, 'day', 900, 900, 5, 20, {})).toBeNull();
    });

    test('a day of the month', () => {
        doc = document.implementation.createHTMLDocument('month');
        doc.body.innerHTML = '<table><tr><td class="schedule" id="d14" data-date="20261214"></td></tr></table>';
        boxes = [];
        place(doc.getElementById('d14'), 0, 0, 100, 100);
        doc.elementFromPoint = elementFromPoint;
        const source = { kind: 'appointment', data: APPOINTMENT };
        expect(dragDrop.pcDragTarget(doc, source, 'month', 50, 50, 0, 20, {})).toMatchObject({ type: 'day', date: '2026-12-14' });
    });
});

describe('pcDragRequests', () => {
    test('a move on the grid, and the move back', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('appt'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'grid', date: '2026-12-12', time: '09:15', provider: '12' });
        // With the length it showed, so a drop of an appointment changed since is refused.
        expect(requests.request.move).toEqual({
            eid: 60, from: '2026-12-11', fromTime: '08:30', fromProvider: '10', fromDuration: '3600',
            to: '2026-12-12', time: '09:15', provider: '12', position: ''
        });
        expect(requests.undo.move).toEqual({
            eid: 60, from: '2026-12-12', fromTime: '09:15', fromProvider: '12',
            to: '2026-12-11', time: '08:30', provider: '10', position: ''
        });
        expect(requests.changesDate).toBe(true);
    });

    test('an appointment put on a Visit List comes back from Undo with the length it had', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('appt'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'list', date: '2026-12-11', time: '08:00', provider: '11', position: 2 });
        expect(requests.request.move).not.toHaveProperty('duration');
        expect(requests.undo.move).toEqual({
            // The list saved no length, so an Undo after someone gives it one is refused.
            eid: 60, from: '2026-12-11', fromTime: '', fromProvider: '11', fromDuration: '0',
            to: '2026-12-11', time: '08:30', provider: '10', position: '', duration: '3600'
        });
    });

    test('an appointment with no length put on a Visit List gets its category\'s length back', () => {
        const $ = grid();
        $('appt').setAttribute('data-hover', JSON.stringify(Object.assign({}, APPOINTMENT, { change: Object.assign({}, APPOINTMENT.change, { duration: '0' }) })));
        const source = dragDrop.pcDragSource($('appt'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'list', date: '2026-12-11', time: '08:00', provider: '11', position: 2 });
        expect(requests.undo.move).not.toHaveProperty('duration');
        expect(requests.undo.move).toMatchObject({ fromDuration: '0' });
    });

    test('a Visit List patient to another place, and back to its own', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('r3'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'list', date: '2026-12-11', time: '08:00', provider: '11', position: 1 });
        expect(requests.request.move).toMatchObject({ eid: 83, fromTime: '', time: '08:00', position: '1' });
        expect(requests.undo.move).toMatchObject({ eid: 83, fromTime: '', time: '08:00', provider: '11', position: '3' });
        // The card's length isn't checked for a patient that was on a list already.
        expect(requests.undo.move).not.toHaveProperty('fromDuration');
    });

    test('a Visit List patient to the grid comes back to its list', () => {
        const $ = grid();
        const source = dragDrop.pcDragSource($('r2'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'grid', date: '2026-12-11', time: '09:00', provider: '12' });
        expect(requests.request.move).toMatchObject({ fromTime: '', time: '09:00', provider: '12', position: '' });
        expect(requests.request.move).not.toHaveProperty('fromDuration');
        expect(requests.undo.move).toMatchObject({ fromTime: '09:00', fromProvider: '12', time: '08:00', provider: '11', position: '2' });
        expect(requests.undo.move).not.toHaveProperty('duration');
    });

    test('a Visit List patient with no Order # comes back last on its list', () => {
        const $ = grid();
        const data = row(82, 2);
        data.change.order = '';
        $('r2').setAttribute('data-hover', JSON.stringify(data));
        const source = dragDrop.pcDragSource($('r2'), 'day');
        const requests = dragDrop.pcDragRequests(source, { type: 'grid', date: '2026-12-11', time: '09:00', provider: '12' });
        expect(requests.undo.move).toMatchObject({ time: '08:00', provider: '11', position: 'last' });
    });

    test('a month drop moves the date only', () => {
        const requests = dragDrop.pcDragRequests({ kind: 'appointment', data: APPOINTMENT }, { type: 'day', date: '2026-12-14' });
        expect(requests.request).toEqual({ reschedule: { eid: 60, from: '2026-12-11', to: '2026-12-14' } });
        expect(requests.undo).toEqual({ reschedule: { eid: 60, from: '2026-12-14', to: '2026-12-11' } });
    });

    test('where it is now is no move', () => {
        const $ = grid();
        const appointment = dragDrop.pcDragSource($('appt'), 'day');
        expect(dragDrop.pcDragIsHome(appointment, { type: 'grid', date: '2026-12-11', time: '08:30', provider: '10' })).toBe(true);
        expect(dragDrop.pcDragIsHome(appointment, { type: 'grid', date: '2026-12-11', time: '08:45', provider: '10' })).toBe(false);
        const patient = dragDrop.pcDragSource($('r2'), 'day');
        expect(dragDrop.pcDragIsHome(patient, { type: 'list', block: $('block'), date: '2026-12-11', provider: '11', position: 2 })).toBe(true);
        expect(dragDrop.pcDragIsHome(patient, { type: 'list', block: $('block'), date: '2026-12-11', provider: '11', position: 1 })).toBe(false);
    });
});

describe('pcSetUpDragDrop', () => {
    test('the pointer coming over what can be dragged marks all of it, for the hand', () => {
        const $ = grid();
        setUp();
        pointer('pointerover', $('apptLink'), 110, 145);
        expect($('appt').classList.contains('pc-draggable')).toBe(true);
        pointer('pointerover', $('r2'), 350, 145);
        expect($('r2').classList.contains('pc-draggable')).toBe(true);
        pointer('pointerover', $('add'), 390, 105);
        expect($('block').classList.contains('pc-draggable')).toBe(false);
        pointer('pointerover', $('header'), 320, 105);
        expect($('block').classList.contains('pc-draggable')).toBe(true);
    });

    test('a mouse drag shows where it goes, saves on the drop and offers Undo', async () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        jest.advanceTimersByTime(150);
        pointer('pointermove', doc, 116, 151);
        expect(calls).toContainEqual(['hideHover']);
        expect($('appt').classList.contains('pc-dragging')).toBe(true);
        pointer('pointermove', doc, 250, 200);
        expect(doc.querySelector('.pc-drop-slot').textContent).toBe('9:15am, Dana Lee');
        expect(doc.querySelector('.pc-drag-ghost').textContent).toBe('Park, Sam → 9:15am, Dana Lee');

        pointer('pointerup', doc, 250, 200);
        jest.advanceTimersByTime(1);
        expect(doc.querySelector('.pc-drag-ghost')).toBeNull();
        expect(doc.querySelector('.pc-drop-slot')).toBeNull();
        expect(calls.filter((c) => c[0] === 'move')).toEqual([['move', {
            eid: 60, from: '2026-12-11', fromTime: '08:30', fromProvider: '10', fromDuration: '3600',
            to: '2026-12-11', time: '09:15', provider: '12', position: '', anyway: false, sure: false, check: false
        }]]);
        await flush();
        expect(calls).toContainEqual(['moved']);
        expect(toast().textContent).toContain('Moved to 9:15am, Dana Lee.');
        // Two lines: the patient's name, then what happened.
        expect(toast().querySelector('.pc-drag-toast-title').textContent).toBe('Park, Sam');
        expect(toast().querySelector('.pc-drag-toast-text').textContent).toBe('Moved to 9:15am, Dana Lee.');
        expect(toast().classList.contains('pc-drag-toast-done')).toBe(true);

        toastButton('Undo').click();
        await flush();
        expect(calls.filter((c) => c[0] === 'move')[1][1]).toEqual({
            eid: 60, from: '2026-12-11', fromTime: '09:15', fromProvider: '12',
            to: '2026-12-11', time: '08:30', provider: '10', position: '', anyway: true, sure: false, check: false
        });
        expect(toast().textContent).toContain('Move undone.');
        jest.advanceTimersByTime(10000);
        expect(toast()).toBeNull();
    });

    test('the drop is where the pointer is let go, which the last move may not have reached', () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        jest.advanceTimersByTime(150);
        pointer('pointermove', doc, 116, 151);
        pointer('pointerup', doc, 250, 200);
        expect(calls.find((c) => c[0] === 'move')[1]).toMatchObject({ time: '09:15', provider: '12' });
    });

    test('a short move is a click, not a drag', () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        jest.advanceTimersByTime(150);
        pointer('pointermove', doc, 112, 147);
        pointer('pointerup', doc, 112, 147);
        const click = new MouseEvent('click', { bubbles: true, cancelable: true });
        $('apptLink').dispatchEvent(click);
        expect(click.defaultPrevented).toBe(false);
        expect(calls).toEqual([]);
    });

    test('the click that ends a drag is held back', () => {
        const $ = grid();
        setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        jest.advanceTimersByTime(150);
        pointer('pointermove', doc, 250, 200);
        pointer('pointerup', doc, 250, 200);
        const click = new MouseEvent('click', { bubbles: true, cancelable: true });
        $('apptLink').dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        jest.advanceTimersByTime(1);
        const later = new MouseEvent('click', { bubbles: true, cancelable: true });
        $('apptLink').dispatchEvent(later);
        expect(later.defaultPrevented).toBe(false);
    });

    test('Escape cancels, and nothing is saved', () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        jest.advanceTimersByTime(150);
        pointer('pointermove', doc, 250, 200);
        doc.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        expect(doc.querySelector('.pc-drag-ghost')).toBeNull();
        expect($('appt').classList.contains('pc-dragging')).toBe(false);
        pointer('pointerup', doc, 250, 200);
        expect(calls.filter((c) => c[0] === 'move')).toEqual([]);
    });

    test('a drop where it was saves nothing', () => {
        const $ = grid();
        const { calls } = setUp();
        drag($('appt'), [110, 145], [120, 146]);
        expect(calls.filter((c) => c[0] === 'move')).toEqual([]);
    });

    test('a Visit List patient moved up its list', async () => {
        const $ = grid();
        const { calls } = setUp();
        drag($('r3'), [350, 165], [350, 123]);
        expect($('r1').classList.contains('pc-drop-before')).toBe(false);
        expect(calls.find((c) => c[0] === 'move')[1]).toMatchObject({ eid: 83, fromTime: '', time: '08:00', provider: '11', position: '1' });
        await flush();
        expect(toast().textContent).toContain('Moved to Home Visits, #1.');
        expect(toast().querySelector('.pc-drag-toast-title').textContent).toBe('Patient 3');
    });

    test('a warning asks first, and Use it anyway saves', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, reason: 'slot_taken', confirm: true }, { saved: true }]);
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toast().textContent).toContain('The slot is taken, use it anyway?');
        expect(calls).not.toContainEqual(['moved']);
        toastButton('Use it anyway').click();
        await flush();
        const moves = calls.filter((c) => c[0] === 'move');
        expect(moves[1][1].anyway).toBe(true);
        expect(calls).toContainEqual(['moved']);
    });

    test('a past block\'s question is answered with sure, and a warning after it with anyway too', async () => {
        const $ = grid();
        const { calls } = setUp([
            { saved: false, reason: 'past_block_provider', confirm: true },
            { saved: false, reason: 'slot_taken', confirm: true },
            { saved: true }
        ]);
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        toastButton('Use it anyway').click();
        await flush();
        toastButton('Use it anyway').click();
        await flush();
        const moves = calls.filter((c) => c[0] === 'move').map((c) => ({ anyway: c[1].anyway, sure: c[1].sure }));
        // A yes to the past block doesn't also pass the calendar's own warnings.
        expect(moves).toEqual([{ anyway: false, sure: false }, { anyway: false, sure: true }, { anyway: true, sure: true }]);
        expect(calls).toContainEqual(['moved']);
    });

    test('a refusal says why; a change by someone else redraws the calendar', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, reason: 'changed' }]);
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toast().textContent).toContain('Someone else changed it.');
        expect(toast().classList.contains('pc-drag-toast-failed')).toBe(true);
        expect(calls).toContainEqual(['moved']);
    });

    test('no other drag starts until the calendar is redrawn after a save', async () => {
        const $ = grid();
        const moves = [];
        let redrawn;
        dragDrop.pcSetUpDragDrop(doc, {
            view: 'day',
            slotHeight: 20,
            confirm: 'never',
            move: (request) => { moves.push(request); return Promise.resolve({ saved: true }); },
            moved: () => new Promise((resolve) => { redrawn = resolve; }),
            text: {}
        });
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        drag($('appt'), [110, 145], [250, 220]);
        expect(moves).toHaveLength(1);
        expect(toast().textContent).toContain('Moving...');

        redrawn();
        await flush();
        expect(toast().textContent).toContain('Moved to 09:15, Dana Lee.');
        drag($('appt'), [110, 145], [250, 220]);
        expect(moves).toHaveLength(2);
    });

    test('Undo of a move to another date says the status is not put back', async () => {
        const $ = grid(Object.assign({}, APPOINTMENT, { change: Object.assign({}, APPOINTMENT.change, { status: '@' }) }));
        $('dana').setAttribute('date', '20261212');
        setUp();
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toastButton('Undo (the status and confirmation are not put back)')).toBeDefined();
    });

    test('Undo of a move to another date says a confirmation is not put back either', async () => {
        const $ = grid(Object.assign({}, APPOINTMENT, { change: Object.assign({}, APPOINTMENT.change, { status: '-', confirmation: 'L/M' }) }));
        $('dana').setAttribute('date', '20261212');
        setUp();
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toastButton('Undo (the status and confirmation are not put back)')).toBeDefined();
    });

    test('a click whose mouse moves at once is still a click', () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145);
        pointer('pointermove', doc, 120, 155);
        expect(doc.querySelector('.pc-drag-ghost')).toBeNull();
        pointer('pointerup', doc, 120, 155);
        expect(calls).toEqual([]);
    });

    test('the message after a move keeps its Undo until the next move', async () => {
        const $ = grid();
        setUp();
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        jest.advanceTimersByTime(600000);
        expect(toastButton('Undo')).toBeDefined();
    });

    test('with the default setting, a drop to another provider asks first, checking before it asks', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, allowed: true }, { saved: true }], 'date_or_provider');
        // A document made for a test has no window to take the focus, so watch focus() instead.
        const focus = jest.spyOn(HTMLElement.prototype, 'focus');
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        const moves = calls.filter((c) => c[0] === 'move');
        expect(moves).toHaveLength(1);
        expect(moves[0][1]).toMatchObject({ time: '09:15', provider: '12', check: true, anyway: false });
        expect(toast().getAttribute('role')).toBe('alertdialog');
        expect(toast().getAttribute('aria-label')).toBe('Park, Sam: Move to 9:15am, Dana Lee?');
        expect(toast().classList.contains('pc-drag-toast-question')).toBe(true);
        expect(toast().querySelector('.pc-drag-toast-title').textContent).toBe('Park, Sam');
        expect(toast().textContent).toContain('Move to 9:15am, Dana Lee?');
        expect(focus.mock.contexts).toContain(toastButton('Move'));
        focus.mockRestore();
        expect(calls).not.toContainEqual(['moved']);

        toastButton('Move').click();
        await flush();
        expect(calls.filter((c) => c[0] === 'move')[1][1]).toMatchObject({ check: false, anyway: false });
        expect(toast().textContent).toContain('Moved to 9:15am, Dana Lee.');
    });

    test('with the default setting, a new time with the same provider saves at once', async () => {
        const $ = grid();
        const { calls } = setUp([], 'date_or_provider');
        drag($('appt'), [110, 145], [150, 205]);
        await flush();
        const moves = calls.filter((c) => c[0] === 'move');
        expect(moves).toHaveLength(1);
        expect(moves[0][1]).toMatchObject({ provider: '10', check: false });
        expect(toast().textContent).toContain('Moved to');
    });

    test('a question carries the warning, and Use it anyway saves', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, reason: 'slot_taken', confirm: true }, { saved: true }], 'always');
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toast().textContent).toContain('Move to 9:15am, Dana Lee? The slot is taken, use it anyway?');
        expect(toast().classList.contains('pc-drag-toast-warning')).toBe(true);
        toastButton('Use it anyway').click();
        await flush();
        expect(calls.filter((c) => c[0] === 'move')[1][1]).toMatchObject({ check: false, anyway: true });
    });

    test('Escape answers a question with Cancel, and nothing is saved', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, allowed: true }], 'always');
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        doc.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        expect(toast()).toBeNull();
        expect(calls.filter((c) => c[0] === 'move')).toHaveLength(1);
    });

    test('a new drop closes an open question before its check starts', async () => {
        const $ = grid();
        const { calls } = setUp([{ saved: false, allowed: true }], 'always');
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toastButton('Move')).toBeDefined();
        calls.length = 0;
        // Its check hasn't answered yet, and the first question is gone already.
        drag($('appt'), [110, 145], [250, 220]);
        expect(toast()).toBeNull();
        const checks = calls.filter((c) => c[0] === 'move');
        expect(checks).toHaveLength(1);
        expect(checks[0][1].check).toBe(true);
    });

    test('a check that is refused says why, without asking', async () => {
        const $ = grid();
        setUp([{ saved: false, reason: 'changed' }], 'always');
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toast().textContent).toContain('Someone else changed it.');
        expect(toastButton('Move')).toBeUndefined();
    });

    test('a post that throws says the move failed, and the next drag still works', async () => {
        const $ = grid();
        let fail = true;
        const moves = [];
        dragDrop.pcSetUpDragDrop(doc, {
            view: 'day',
            slotHeight: 20,
            confirm: 'never',
            move: (request) => {
                if (fail) {
                    throw new Error('no session');
                }
                moves.push(request);
                return Promise.resolve({ saved: true });
            },
            text: {}
        });
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(toast().textContent).toContain('The appointment was not moved.');
        fail = false;
        drag($('appt'), [110, 145], [250, 200]);
        await flush();
        expect(moves).toHaveLength(1);
    });

    test('a finger drags only after resting; a swipe scrolls', () => {
        const $ = grid();
        const { calls } = setUp();
        pointer('pointerdown', $('appt'), 110, 145, 'touch');
        pointer('pointermove', doc, 110, 170, 'touch');
        jest.advanceTimersByTime(500);
        expect(doc.querySelector('.pc-drag-ghost')).toBeNull();
        pointer('pointerup', doc, 110, 170, 'touch');

        pointer('pointerdown', $('appt'), 110, 145, 'touch');
        jest.advanceTimersByTime(400);
        expect(doc.querySelector('.pc-drag-ghost')).not.toBeNull();
        const scroll = new Event('touchmove', { bubbles: true, cancelable: true });
        doc.dispatchEvent(scroll);
        expect(scroll.defaultPrevented).toBe(true);
        pointer('pointermove', doc, 250, 200, 'touch');
        pointer('pointerup', doc, 250, 200, 'touch');
        expect(calls.find((c) => c[0] === 'move')[1]).toMatchObject({ time: '09:15', provider: '12' });
    });
});
