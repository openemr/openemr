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

/** The fewest characters searched, as PatientLookupTerm::MIN_LENGTH. */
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
 *        with %s), inactive, deceased, more, none, failed, deceasedConfirm, and found (with %s)
 * @param {(patient: PatientMatch) => void} options.onChoose called with the patient chosen
 * @param {() => void} [options.onEdit] called when the text changes after a patient was chosen
 * @param {(result: LookupResult|null) => void} [options.onResults] called after each search,
 *        with null when the term is too short or the search failed
 * @param {() => string} [options.by] 'ssn' to search the end of the SSN
 * @param {Element} [options.anchor] the element the list follows, such as the input group
 *        around the box; the box itself by default
 * @param {HTMLElement} [options.noneElement] shown in place of the list when no one matches,
 *        such as a link to add a new patient; hidden otherwise
 * @param {boolean} [options.inline] keep the list in place under the box, as the popup does,
 *        rather than over the page, and keep it open when the box loses focus
 * @param {typeof fetch} [options.fetchFn]
 * @param {(message: string) => boolean} [options.confirmFn]
 * @param {number} [options.delay]
 * @returns {{search: () => Promise<void>, close: () => void, setChosen: (chosen: boolean) => void}}
 */
export function attachPatientLookup(input, options) {
    const labels = options.labels;
    const fetchFn = options.fetchFn ?? window.fetch.bind(window);
    const confirmFn = options.confirmFn ?? ((message) => window.confirm(message));
    const delay = options.delay ?? DELAY;
    const by = options.by ?? (() => '');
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
    let lastTerm = null;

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

    function row(patient, index) {
        const item = doc.createElement('li');
        item.id = listId + '-' + index;
        item.className = 'patient-lookup-option' + (patient.inactive || patient.deceased ? ' patient-lookup-unavailable' : '');
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', 'false');
        const name = doc.createElement('span');
        name.className = 'patient-lookup-name';
        name.textContent = patient.name;
        item.append(name);
        const mark = statusText(patient, labels);
        if (mark !== '') {
            const badge = doc.createElement('span');
            badge.className = 'badge badge-secondary patient-lookup-status';
            badge.textContent = mark;
            item.append(' ', badge);
        }
        const details = detailText(patient, labels);
        if (details !== '') {
            const line = doc.createElement('span');
            line.className = 'patient-lookup-details';
            line.textContent = details;
            item.append(line);
        }
        // mousedown keeps the focus in the box, so it does not close the list first.
        item.addEventListener('mousedown', (event) => event.preventDefault());
        item.addEventListener('click', () => choose(index));
        return item;
    }

    function render(result) {
        patients = result.patients;
        list.replaceChildren(...patients.map(row));
        const none = patients.length === 0 && options.noneElement !== undefined;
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
            list.append(note(labels.more, 'patient-lookup-more'));
        }
        status.textContent = patients.length === 0 ? labels.none : labels.found.replace('%s', String(patients.length));
        setExpanded(true);
        // The popup has the first patient ready for Enter; over a form, nothing until the arrows.
        setActive(options.inline && patients.length > 0 ? 0 : -1);
    }

    function fail() {
        patients = [];
        showNone(false);
        list.replaceChildren(note(labels.failed, 'patient-lookup-failed text-danger'));
        status.textContent = labels.failed;
        setExpanded(true);
    }

    function clear() {
        patients = [];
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
        const key = by() + '|' + term;
        if (term.length < MIN_LENGTH) {
            sequence += 1;
            lastTerm = null;
            clear();
            options.onResults?.(null);
            return;
        }
        if (key === lastTerm && patients.length > 0) {
            setExpanded(true);
            return;
        }
        lastTerm = key;
        sequence += 1;
        const mine = sequence;
        let result;
        try {
            result = await fetchMatches({ endpoint: options.endpoint, csrf: options.csrf, term, by: by(), fetchFn });
        } catch (error) {
            if (mine === sequence) {
                lastTerm = null;
                fail();
                options.onResults?.(null);
            }
            console.error(error);
            return;
        }
        // A later keystroke has already asked again.
        if (mine !== sequence) {
            return;
        }
        render(result);
        options.onResults?.(result);
    }

    function choose(index) {
        const patient = patients[index];
        if (!patient) {
            return;
        }
        if (patient.deceased && !confirmFn(labels.deceasedConfirm.replace('%s', patient.name))) {
            return;
        }
        chosen = true;
        input.value = patient.name;
        lastTerm = by() + '|' + patient.name;
        close();
        options.onChoose(patient);
    }

    input.addEventListener('input', () => {
        if (chosen) {
            chosen = false;
            options.onEdit?.();
        }
        clearTimeout(timer);
        timer = setTimeout(search, delay);
    });

    input.addEventListener('keydown', (event) => {
        const open = !list.hidden && patients.length > 0;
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

    input.addEventListener('blur', () => {
        clearTimeout(timer);
        close();
    });

    return {
        search,
        close,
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
 * @returns {{endpoint: string, csrf: string, labels: Record<string, string>}}
 */
export function lookupSettings(element) {
    return {
        endpoint: element.dataset.lookupEndpoint ?? '',
        csrf: element.dataset.lookupCsrf ?? '',
        labels: JSON.parse(element.dataset.lookupLabels ?? '{}'),
    };
}
