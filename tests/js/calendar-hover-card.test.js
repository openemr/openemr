/**
 * @jest-environment jsdom
 */

/**
 * Calendar hover box (library/js/calendarHoverCard.js): the box of an appointment, a Visit
 * List patient or a block opens after the pointer rests on it or at once on keyboard focus,
 * shows its fields as text, and its buttons edit the appointment and open the chart.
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
    fs.readFileSync(path.resolve(__dirname, '../../library/js/calendarHoverCard.js'), 'utf8') +
    '\nreturn { pcHoverCardData, pcBuildHoverCard, pcPlaceHoverCard, pcSetUpHoverCards };'
)();

const LABELS = {
    visitList: 'Visit List', order: 'Order #', time: 'Time', provider: 'Provider',
    status: 'Status', phoneCell: 'Mobile Phone', comment: 'Comment', patients: 'Patients'
};
const TEXT = { edit: 'Edit appointment', openPatient: 'Open patient', openGroup: 'Open group', details: 'Details' };

const PATIENT = {
    kind: 'patient', heading: 'Park, Sam', pid: 12, gid: 0,
    fields: { comment: '<b>gate</b> & dog', time: '13:30–14:00', status: '@ Arrived', repeats: 'Repeating appointment' }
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
        const buttons = Array.from(card.querySelectorAll('button')).map((b) => b.textContent);
        expect(buttons).toEqual(['Edit appointment', 'Open patient']);
    });

    test('a block has only Edit, a group has Open group', () => {
        const card = document.createElement('div');
        hoverCard.pcBuildHoverCard(card, BLOCK, { labels: LABELS, text: TEXT });
        expect(Array.from(card.querySelectorAll('button')).map((b) => b.textContent)).toEqual(['Edit appointment']);

        hoverCard.pcBuildHoverCard(card, { kind: 'group', heading: 'Group', pid: 0, gid: 5, fields: {} }, { labels: LABELS, text: TEXT });
        expect(Array.from(card.querySelectorAll('button')).map((b) => b.textContent)).toEqual(['Edit appointment', 'Open group']);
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
        card.querySelector('[data-pc-hover-action="patient"]').click();

        api.show(document.getElementById('row'), { x: 10, y: 10 });
        card.querySelector('[data-pc-hover-action="edit"]').click();
        expect(calls).toEqual([['edit', 'appt'], ['patient', 12], ['edit', 'row']]);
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

    function key(target, name, shift) {
        const event = new KeyboardEvent('keydown', { key: name, shiftKey: !!shift, bubbles: true, cancelable: true });
        target.dispatchEvent(event);
        return event;
    }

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
        const last = card.querySelectorAll('button')[1];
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
});
