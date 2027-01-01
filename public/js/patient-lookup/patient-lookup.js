/**
 * Live patient search: as a person types a name, DOB, phone number or ID into a box, the
 * patients that match are listed under it. Used by the appointment dialog's Patient box and
 * the Patient Finder popup (interface/main/calendar/find_patient_popup.php), which answers
 * the search (src/Patient/Lookup/PatientLookupEndpoint.php).
 *
 * The box is an ARIA combobox: the arrow keys move through the list, Enter chooses, Escape
 * closes it. Inactive and deceased patients are marked and listed last; choosing a deceased
 * patient asks first.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * The fewest characters searched, as PatientLookupTerm::MIN_LENGTH. A site can ask for more
 * (gbl_live_patient_search_min_chars), which comes as options.minLength.
 */
export const MIN_LENGTH = 1;

/** How long typing must pause before a search, in milliseconds. */
export const DELAY = 250;

let lookupCount = 0;

/**
 * @typedef {object} PatientMatch
 * @property {number} pid
 * @property {string} externalId
 * @property {string} lname
 * @property {string} fname
 * @property {string} name
 * @property {string} dob Y-m-d, or '' when not recorded
 * @property {string} dobText the DOB in the site's date format
 * @property {string} phone
 * @property {boolean} inactive
 * @property {boolean} deceased
 */

/**
 * @typedef {object} LookupResult
 * @property {PatientMatch[]} patients
 * @property {boolean} more
 */

/**
 * The words a list row shows under the name: DOB, phone and ID, each only when there is one.
 *
 * @param {PatientMatch} patient
 * @param {Record<string, string>} labels
 * @returns {string}
 */
export function detailText(patient, labels) {
    return [
        patient.dobText === '' ? '' : labels.dob.replace('%s', patient.dobText),
        patient.phone === '' ? '' : labels.phone.replace('%s', patient.phone),
        patient.externalId === '' ? '' : labels.id.replace('%s', patient.externalId),
    ].filter((part) => part !== '').join(' · ');
}

/**
 * The mark a row carries: deceased before inactive, since a deceased patient is also inactive.
 *
 * @param {PatientMatch} patient
 * @param {Record<string, string>} labels
 * @returns {string} '' for an active, living patient
 */
export function statusText(patient, labels) {
    if (patient.deceased) {
        return labels.deceased;
    }
    return patient.inactive ? labels.inactive : '';
}

/**
 * Where the typed words match a piece of text: the start of any of its words, ignoring case.
 * Used to highlight what matched in a row.
 *
 * @param {string} text
 * @param {string} term what was typed
 * @returns {Array<[number, number]>} [start, end) ranges, in order, not overlapping
 */
export function matchRanges(text, term) {
    const lower = text.toLowerCase();
    // Lowercasing can lengthen a character (İ becomes i and a combining dot), so each position
    // in the lowercased text is kept with the start and end of its character in the original.
    const origins = [];
    let offset = 0;
    for (const character of text) {
        const origin = [offset, offset + character.length];
        origins.push(...Array(character.toLowerCase().length).fill(origin));
        offset = origin[1];
    }
    const ranges = [];
    for (const word of term.toLowerCase().split(/[\s,]+/).filter((w) => w !== '')) {
        let from = 0;
        while (from <= lower.length - word.length) {
            const at = lower.indexOf(word, from);
            if (at < 0) {
                break;
            }
            if (at === 0 || /[\s,'-]/.test(lower[at - 1])) {
                ranges.push([origins[at][0], origins[at + word.length - 1][1]]);
                break;
            }
            from = at + 1;
        }
    }
    ranges.sort((a, b) => a[0] - b[0]);
    return ranges.reduce((merged, range) => {
        const last = merged[merged.length - 1];
        if (last && range[0] <= last[1]) {
            last[1] = Math.max(last[1], range[1]);
        } else {
            merged.push([...range]);
        }
        return merged;
    }, []);
}

/**
 * Whether a number (phone, DOB) holds the digits typed, when at least four were typed.
 *
 * @param {string} value
 * @param {string} term
 * @returns {boolean}
 */
function digitsMatch(value, term) {
    const digits = term.replace(/\D+/g, '');
    return digits.length >= 4 && value.replace(/\D+/g, '').includes(digits);
}

/**
 * The initials shown in a row's circle: first and last name.
 *
 * @param {PatientMatch} patient
 * @returns {string}
 */
export function initials(patient) {
    const first = (patient.fname ?? '').trim().charAt(0);
    const last = (patient.lname ?? '').trim().charAt(0);
    return (first + last).toUpperCase();
}

/**
 * Ask the server for the patients matching a term.
 *
 * @param {object} request
 * @param {string} request.endpoint
 * @param {string} request.csrf
 * @param {string} request.term
 * @param {string} request.by 'ssn', or '' for name, DOB, phone and ID
 * @param {typeof fetch} request.fetchFn
 * @returns {Promise<LookupResult>}
 */
export async function fetchMatches({ endpoint, csrf, term, by, fetchFn }) {
    const body = new URLSearchParams({ patient_lookup: '1', term, by, csrf_token_form: csrf });
    const response = await fetchFn(endpoint, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    });
    if (!response.ok) {
        throw new Error('Patient search failed: ' + response.status);
    }
    const data = await response.json();
    return {
        patients: Array.isArray(data.patients) ? data.patients : [],
        more: data.more === true,
        incomplete: data.incomplete === true,
    };
}

/**
 * Turn a text box into a live patient search.
 *
 * @param {HTMLInputElement} input
 * @param {object} options
 * @param {string} options.endpoint the URL that answers the search
 * @param {string} options.csrf the session's CSRF token
 * @param {Record<string, string>} options.labels translated words: dob, phone and id (each
 *        with %s), inactive, deceased, more, moreSsn (more, in an SSN search), none, failed,
 *        deceasedConfirm, and found (with %s)
 * @param {(patient: PatientMatch) => void} options.onChoose called with the patient chosen
 * @param {() => void} [options.onEdit] called when the text changes after a patient was chosen
 * @param {(result: LookupResult|null) => void} [options.onResults] called after each search,
 *        with null when the term is too short or the search failed
 * @param {() => string} [options.by] 'ssn' to search the end of the SSN
 * @param {Element} [options.anchor] the element the list follows, such as the input group
 *        around the box; the box itself by default
 * @param {HTMLElement} [options.noneElement] shown in place of the list when no one matches,
 *        such as a link to add a new patient; hidden otherwise. A dropdown (not inline) stays
 *        closed when no one matches, with or without one.
 * @param {boolean} [options.inline] keep the list in place under the box, as the popup does,
 *        rather than over the page, and keep it open when the box loses focus
 * @param {number} [options.minLength] the characters typed before a search starts; fewer
 *     asks for more (labels.short). An SSN search has its own minimum, which the server checks.
 * @param {typeof fetch} [options.fetchFn]
 * @param {(message: string) => boolean} [options.confirmFn]
 * @param {number} [options.delay]
 * @returns {{search: () => Promise<void>, close: () => void, reset: () => void, setChosen: (chosen: boolean) => void}}
 */
export function attachPatientLookup(input, options) {
    const labels = options.labels;
    const fetchFn = options.fetchFn ?? window.fetch.bind(window);
    const confirmFn = options.confirmFn ?? ((message) => window.confirm(message));
    const delay = options.delay ?? DELAY;
    const by = options.by ?? (() => '');
    const minLength = options.minLength ?? MIN_LENGTH;
    const doc = input.ownerDocument;

    lookupCount += 1;
    const listId = (input.id || 'patient-lookup') + '-list-' + lookupCount;
    const list = doc.createElement('ul');
    list.id = listId;
    list.className = 'patient-lookup-list list-unstyled' + (options.inline ? ' patient-lookup-inline' : '');
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    const status = doc.createElement('div');
    status.className = 'sr-only';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    (options.anchor ?? input).insertAdjacentElement('afterend', list);
    list.insertAdjacentElement('afterend', status);

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', listId);
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('autocomplete', 'off');

    /** @type {PatientMatch[]} */
    let patients = [];
    let active = -1;
    let timer = null;
    let sequence = 0;
    let chosen = false;
    /** The search the rows on screen answer, or null when none do. */
    let shownKey = null;
    /** The search waiting for its answer, or null. */
    let pendingKey = null;

    /** The search the box asks for now. */
    function currentKey() {
        return by() + '|' + input.value.trim();
    }

    /** Whether the rows on screen answer what the box holds now, so one may be chosen. */
    function fresh() {
        return shownKey !== null && shownKey === currentKey();
    }

    /** Mark the rows as answering earlier text, or not. */
    function setStale(stale) {
        list.classList.toggle('patient-lookup-stale', stale);
        list.setAttribute('aria-busy', stale ? 'true' : 'false');
    }

    function showNone(shown) {
        if (options.noneElement) {
            options.noneElement.hidden = !shown;
        }
    }

    function setExpanded(open) {
        list.hidden = !open;
        input.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open) {
            setActive(-1);
        }
    }

    function close() {
        if (!options.inline) {
            // An answer still on its way must not open the list again.
            sequence += 1;
            pendingKey = null;
            clearTimeout(timer);
            setExpanded(false);
        }
    }

    function setActive(index) {
        active = index;
        list.querySelectorAll('[role="option"]').forEach((option, i) => {
            option.setAttribute('aria-selected', i === index ? 'true' : 'false');
            option.classList.toggle('active', i === index);
            if (i === index && typeof option.scrollIntoView === 'function') {
                option.scrollIntoView({ block: 'nearest' });
            }
        });
        if (index < 0) {
            input.removeAttribute('aria-activedescendant');
        } else {
            input.setAttribute('aria-activedescendant', listId + '-' + index);
        }
    }

    function note(text, className) {
        const item = doc.createElement('li');
        item.className = 'patient-lookup-note ' + className;
        item.textContent = text;
        return item;
    }

    /**
     * Text with the ranges that matched marked.
     *
     * @param {HTMLElement} parent
     * @param {string} text
     * @param {Array<[number, number]>} ranges
     */
    function appendMarked(parent, text, ranges) {
        let at = 0;
        for (const [start, end] of ranges) {
            parent.append(text.slice(at, start));
            const mark = doc.createElement('mark');
            mark.className = 'patient-lookup-match';
            mark.textContent = text.slice(start, end);
            parent.append(mark);
            at = end;
        }
        parent.append(text.slice(at));
    }

    /**
     * One detail: its label in muted text around the value, as the translated words put it
     * ("DOB %s").
     */
    function detail(template, value, matched) {
        const part = doc.createElement('span');
        part.className = 'patient-lookup-detail';
        const [before, after = ''] = template.split('%s');
        const label = (text) => {
            const span = doc.createElement('span');
            span.className = 'patient-lookup-label';
            span.textContent = text;
            return span;
        };
        if (before !== '') {
            part.append(label(before));
        }
        const strong = doc.createElement('span');
        strong.className = 'patient-lookup-value';
        if (matched) {
            appendMarked(strong, value, [[0, value.length]]);
        } else {
            strong.textContent = value;
        }
        part.append(strong);
        if (after !== '') {
            part.append(label(after));
        }
        return part;
    }

    function row(patient, index, term) {
        const item = doc.createElement('li');
        item.id = listId + '-' + index;
        item.className = 'patient-lookup-option' + (patient.inactive || patient.deceased ? ' patient-lookup-unavailable' : '');
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', 'false');

        const avatar = doc.createElement('span');
        avatar.className = 'patient-lookup-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = initials(patient);
        item.append(avatar);

        const body = doc.createElement('span');
        body.className = 'patient-lookup-body';
        const top = doc.createElement('span');
        top.className = 'patient-lookup-top';
        const name = doc.createElement('span');
        name.className = 'patient-lookup-name';
        appendMarked(name, patient.name, matchRanges(patient.name, term));
        top.append(name);
        const mark = statusText(patient, labels);
        if (mark !== '') {
            const badge = doc.createElement('span');
            badge.className = 'badge patient-lookup-status ' + (patient.deceased ? 'badge-dark' : 'badge-warning');
            badge.textContent = mark;
            top.append(' ', badge);
        }
        body.append(top);

        const parts = [];
        if (patient.dobText !== '') {
            const typed = term.trim();
            parts.push(detail(labels.dob, patient.dobText,
                typed.length >= 4 && (patient.dobText.startsWith(typed) || patient.dob.startsWith(typed))));
        }
        if (patient.phone !== '') {
            parts.push(detail(labels.phone, patient.phone, digitsMatch(patient.phone, term)));
        }
        if (patient.externalId !== '') {
            parts.push(detail(labels.id, patient.externalId,
                patient.externalId.toLowerCase().startsWith(term.trim().toLowerCase())));
        }
        if (parts.length > 0) {
            const line = doc.createElement('span');
            line.className = 'patient-lookup-details';
            // The whole line, for screen readers and as a tooltip.
            line.title = detailText(patient, labels);
            parts.forEach((part, i) => {
                if (i > 0) {
                    const dot = doc.createElement('span');
                    dot.className = 'patient-lookup-separator';
                    dot.setAttribute('aria-hidden', 'true');
                    dot.textContent = ' · ';
                    line.append(dot);
                }
                line.append(part);
            });
            body.append(line);
        }
        item.append(body);
        // mousedown keeps the focus in the box, so it does not close the list first.
        item.addEventListener('mousedown', (event) => event.preventDefault());
        item.addEventListener('click', () => choose(index));
        return item;
    }

    function render(result, term, key) {
        patients = result.patients;
        shownKey = key;
        setStale(false);
        // Too little was typed to search (an SSN search of fewer than four digits): ask for
        // more, rather than say no one matched and offer to add a patient.
        if (result.incomplete) {
            showNone(false);
            list.replaceChildren(note(labels.incomplete, 'patient-lookup-incomplete'));
            status.textContent = labels.incomplete;
            setExpanded(true);
            setActive(-1);
            return;
        }
        list.replaceChildren(...patients.map((patient, index) => row(patient, index, term)));
        const none = patients.length === 0 && (options.noneElement !== undefined || !options.inline);
        showNone(none);
        if (none) {
            status.textContent = labels.none;
            setExpanded(false);
            return;
        }
        if (patients.length === 0) {
            list.append(note(labels.none, 'patient-lookup-none'));
        }
        if (result.more) {
            list.append(note(by() === 'ssn' ? labels.moreSsn : labels.more, 'patient-lookup-more'));
        }
        status.textContent = patients.length === 0 ? labels.none : labels.found.replace('%s', String(patients.length));
        setExpanded(true);
        // The first patient is ready for Enter, so typing part of a name and Enter chooses it.
        setActive(patients.length > 0 ? 0 : -1);
    }

    function fail() {
        patients = [];
        shownKey = null;
        setStale(false);
        setActive(-1);
        showNone(false);
        list.replaceChildren(note(labels.failed, 'patient-lookup-failed text-danger'));
        status.textContent = labels.failed;
        setExpanded(true);
    }

    // Fewer characters than the site asks for: say how many, rather than search. The note
    // keeps the text it answers, so typing more takes it back as it does "No patients found".
    function showShort(key) {
        patients = [];
        shownKey = key;
        setStale(false);
        setActive(-1);
        showNone(false);
        const text = (labels.short ?? '').replace('%s', String(minLength));
        list.replaceChildren(note(text, 'patient-lookup-incomplete'));
        status.textContent = text;
        setExpanded(true);
    }

    function clear() {
        patients = [];
        shownKey = null;
        setStale(false);
        showNone(false);
        list.replaceChildren();
        status.textContent = '';
        setExpanded(false);
        if (options.inline) {
            list.hidden = true;
        }
    }

    async function search() {
        clearTimeout(timer);
        const term = input.value.trim();
        const key = currentKey();
        if (term.length < MIN_LENGTH) {
            sequence += 1;
            pendingKey = null;
            clear();
            options.onResults?.(null);
            return;
        }
        if (by() !== 'ssn' && Array.from(term).length < minLength) {
            sequence += 1;
            pendingKey = null;
            showShort(key);
            options.onResults?.(null);
            return;
        }
        // The rows on screen already answer this text: show them again, and drop a search for
        // other text still on its way, so its answer cannot replace them.
        if (key === shownKey && patients.length > 0) {
            if (pendingKey !== null) {
                sequence += 1;
                pendingKey = null;
            }
            setStale(false);
            setExpanded(true);
            if (active < 0) {
                setActive(0);
            }
            return;
        }
        // The same search is on its way.
        if (key === pendingKey) {
            return;
        }
        pendingKey = key;
        sequence += 1;
        const mine = sequence;
        let result;
        try {
            result = await fetchMatches({ endpoint: options.endpoint, csrf: options.csrf, term, by: by(), fetchFn });
        } catch (error) {
            if (mine === sequence) {
                pendingKey = null;
                // The box changed while this was on its way; the search for the new text is coming.
                if (key === currentKey()) {
                    fail();
                    options.onResults?.(null);
                }
            }
            console.error(error);
            return;
        }
        // A later keystroke has already asked again, or the list was dismissed.
        if (mine !== sequence) {
            return;
        }
        pendingKey = null;
        // The box changed while this was on its way; the search for the new text is coming.
        if (key !== currentKey()) {
            return;
        }
        render(result, term, key);
        options.onResults?.(result);
    }

    function choose(index) {
        const patient = patients[index];
        // Only a row that answers what the box holds now: rows for earlier text are stale.
        if (!patient || !fresh()) {
            return;
        }
        if (patient.deceased && !confirmFn(labels.deceasedConfirm.replace('%s', patient.name))) {
            return;
        }
        chosen = true;
        input.value = patient.name;
        shownKey = null;
        close();
        options.onChoose(patient);
    }

    input.addEventListener('input', () => {
        if (chosen) {
            chosen = false;
            options.onEdit?.();
        }
        // The list on screen is for the text before this keystroke: nothing in it may be
        // chosen, nor is highlighted, until the new list arrives.
        setActive(-1);
        setStale(patients.length > 0 && !fresh());
        // "No patients found" was for the earlier text: take it back, with the offer to add a
        // patient, until the search for this text finds no one too.
        if (patients.length === 0 && shownKey !== null && !fresh()) {
            shownKey = null;
            showNone(false);
            list.querySelectorAll('.patient-lookup-none, .patient-lookup-incomplete').forEach((note) => note.remove());
            status.textContent = '';
            options.onResults?.(null);
        }
        clearTimeout(timer);
        timer = setTimeout(search, delay);
    });

    input.addEventListener('keydown', (event) => {
        // The keys belong to the input method while it composes a character.
        if (event.isComposing) {
            return;
        }
        // Rows for earlier text do not count: the keys search again instead.
        const open = !list.hidden && patients.length > 0 && fresh();
        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                if (!open) {
                    search();
                    return;
                }
                setActive(Math.min(active + 1, patients.length - 1));
                break;
            case 'ArrowUp':
                if (open) {
                    event.preventDefault();
                    setActive(Math.max(active - 1, 0));
                }
                break;
            case 'Enter':
                // Enter in the box never submits the form around it.
                event.preventDefault();
                if (open && active >= 0) {
                    choose(active);
                } else {
                    search();
                }
                break;
            case 'Escape':
                if (!list.hidden && !options.inline) {
                    event.preventDefault();
                    event.stopPropagation();
                    close();
                }
                break;
            case 'Tab':
                close();
                break;
            default:
                break;
        }
    });

    // A dropdown closes, with any search still to come; an inline list stays, and is searched.
    input.addEventListener('blur', close);

    return {
        search,
        close,
        /** Drop the list, its notes and any search under way. */
        reset() {
            clearTimeout(timer);
            sequence += 1;
            pendingKey = null;
            clear();
        },
        setChosen(value) {
            chosen = value;
        },
    };
}

/**
 * The search settings an element carries in its data-lookup-* attributes
 * (templates/patient/lookup/lookup_attributes.html.twig).
 *
 * @param {HTMLElement} element
 * @returns {{endpoint: string, csrf: string, minLength: number, labels: Record<string, string>}}
 */
export function lookupSettings(element) {
    const minLength = Number.parseInt(element.dataset.lookupMinLength ?? '', 10);
    return {
        endpoint: element.dataset.lookupEndpoint ?? '',
        csrf: element.dataset.lookupCsrf ?? '',
        minLength: Number.isNaN(minLength) || minLength < MIN_LENGTH ? MIN_LENGTH : minLength,
        labels: JSON.parse(element.dataset.lookupLabels ?? '{}'),
    };
}
