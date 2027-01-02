/**
 * The appointment's Reason field: one or more reasons, each a tag that can be dragged into another
 * place or removed, with a box to type one in and an arrow that opens the Appointment Reasons list.
 * The appointment dialogs (interface/main/calendar/add_edit_event.js) and the calendar's hover box
 * (calendarHoverCard.js) both use it.
 *
 * Reasons are saved as one text, separated by "; " (OpenEMR\Appointment\AppointmentReason), so a
 * reason has no semicolon in it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// The menu gets a search box and group headings once it offers more reasons than this.
var APPOINTMENT_REASONS_SEARCH_ABOVE = 10;

// The reasons in a text, as the server splits it: trimmed, none empty, none twice.
function appointmentReasonsSplit(text) {
    var seen = [];
    return String(text || '').split(';').map(function (part) {
        return part.replace(/\s+/g, ' ').trim();
    }).filter(function (reason) {
        var key = reason.toLowerCase();
        if (key === '' || seen.indexOf(key) !== -1) {
            return false;
        }
        seen.push(key);
        return true;
    });
}

/**
 * Builds the field in root and returns {value, set, focus, close, destroy}. Call destroy before
 * taking the field off a page that stays open: Sortable keeps what it isn't told to let go of.
 *
 * @param {HTMLElement} root    an empty element
 * @param {Object}      options value: the reasons, as saved; choices: the list's active options,
 *                              [{title, code, group}]; maxLength; inputId; label: the text box's
 *                              accessible name when no <label> names it; disabled; text: the
 *                              translated wording; onChange(value): called when the value changes,
 *                              text still in the box included; onEnter(): Enter in an empty box;
 *                              onMenu(open): called before the menu opens and after it closes.
 *                              With it the caller makes room for the menu in the page, and a
 *                              click outside the field leaves it open: the caller calls close().
 *                              Without it the menu floats over the page
 */
function setUpAppointmentReasons(root, options) {
    var doc = root.ownerDocument;
    var text = options.text || {};
    var choices = Array.isArray(options.choices) ? options.choices : [];
    var grouped = choices.length > APPOINTMENT_REASONS_SEARCH_ABOVE;
    var reasons = appointmentReasonsSplit(options.value);
    var rows = [];

    var make = function (tag, className, parent) {
        var element = doc.createElement(tag);
        element.className = className;
        if (tag === 'button') {
            element.type = 'button';
            element.disabled = !!options.disabled;
        }
        if (parent) {
            parent.appendChild(element);
        }
        return element;
    };
    var icon = function (name, parent) {
        make('i', 'fa fa-' + name, parent).setAttribute('aria-hidden', 'true');
    };
    var indexOf = function (title) {
        var key = title.toLowerCase();
        return reasons.findIndex(function (reason) {
            return reason.toLowerCase() === key;
        });
    };

    root.textContent = '';
    root.classList.add('appt-reasons');
    var box = make('div', 'appt-reasons-box', root);
    var field = make('div', 'appt-reasons-field', box);
    var tags = make('div', 'appt-reasons-tags', field);
    tags.setAttribute('role', 'list');
    var input = make('input', 'appt-reasons-input', field);
    // No type attribute, here and on the search box: pages style input[type=text] with a border.
    input.autocomplete = 'off';
    input.disabled = !!options.disabled;
    if (options.maxLength) {
        input.maxLength = options.maxLength;
    }
    if (options.inputId) {
        input.id = options.inputId;
    }
    if (options.label) {
        input.setAttribute('aria-label', options.label);
    }
    input.title = text.hint || '';
    var error = make('div', 'appt-reasons-error', root);
    error.setAttribute('role', 'alert');
    error.hidden = true;
    var status = make('div', 'sr-only', root);
    status.setAttribute('aria-live', 'polite');
    var toggle = null;
    var menu = null;
    var search = null;
    var none = null;

    var showError = function (message) {
        error.textContent = message;
        error.hidden = message === '';
    };
    // What is typed but not yet a tag counts too, so a save never loses it.
    var value = function () {
        return appointmentReasonsSplit(reasons.concat([input.value]).join(';')).join('; ');
    };
    var changed = function () {
        if (options.onChange) {
            options.onChange(value());
        }
    };

    var draw = function () {
        tags.textContent = '';
        reasons.forEach(function (reason, index) {
            var tag = make('span', 'appt-reason', tags);
            tag.setAttribute('role', 'listitem');
            tag.setAttribute('data-index', String(index));
            tag.setAttribute('aria-label', reason + ', ' + (index + 1) + '/' + reasons.length);
            if (!options.disabled) {
                tag.tabIndex = 0;
                tag.title = text.moveHint || '';
                tag.setAttribute('aria-keyshortcuts', 'Alt+ArrowLeft Alt+ArrowRight Delete');
            }
            make('span', 'appt-reason-title', tag).textContent = reason;
            var remove = make('button', 'appt-reason-remove', tag);
            remove.tabIndex = -1; // Delete removes it from the keyboard
            remove.setAttribute('aria-label', (text.remove || 'Remove %s').replace('%s', reason));
            icon('times', remove);
        });
        rows.forEach(function (row) {
            var picked = indexOf(row.choice.title) !== -1;
            row.button.setAttribute('aria-pressed', picked ? 'true' : 'false');
            row.button.classList.toggle('appt-reasons-picked', picked);
        });
        place(false); // the field may have grown or shrunk by a line
    };
    var focusTag = function (index) {
        var tag = tags.children[Math.min(index, tags.children.length - 1)];
        (tag || input).focus();
    };

    // Adds reasons at the end; false when that would be longer than can be saved.
    var add = function (titles) {
        var added = titles.filter(function (title) {
            return indexOf(title) === -1;
        }).map(function (title) {
            // A typed reason that is on the list is written as it is there.
            var choice = choices.find(function (candidate) {
                return candidate.title.toLowerCase() === title.toLowerCase();
            });
            return choice ? choice.title : title;
        });
        var next = reasons.concat(added);
        // Counted in characters, as the server does, not in UTF-16 units.
        if (options.maxLength && Array.from(next.join('; ')).length > options.maxLength) {
            showError(text.tooLong || 'The reasons are too long.');
            return false;
        }
        showError('');
        reasons = next;
        draw();
        return true;
    };
    // The typed text becomes tags; false when it is too long. It then stays in the box and is still
    // part of the value, so a save is refused rather than made without it.
    var take = function () {
        var taken = add(appointmentReasonsSplit(input.value));
        if (taken) {
            input.value = '';
        }
        changed();
        return taken;
    };
    var removeAt = function (index) {
        reasons.splice(index, 1);
        showError('');
        draw();
        changed();
    };
    var moveTo = function (from, to) {
        if (from === to || to < 0 || to >= reasons.length) {
            return;
        }
        reasons.splice(to, 0, reasons.splice(from, 1)[0]);
        draw();
        status.textContent = reasons[to] + ', ' + (to + 1) + '/' + reasons.length;
        changed();
    };

    input.addEventListener('input', function () {
        showError('');
        if (input.value.indexOf(';') !== -1) {
            take();
        } else {
            changed();
        }
    });
    input.addEventListener('blur', function () {
        // Not at once: the new tag can move a button that is being clicked. The text is part of
        // the value already.
        doc.defaultView.setTimeout(function () {
            if (input.value.trim() !== '' && doc.activeElement !== input) {
                take();
            }
        }, 250);
    });
    input.addEventListener('keydown', function (e) {
        if (e.isComposing) {
            return;
        }
        if (e.key === 'Enter') {
            // Never submits the form around it.
            e.preventDefault();
            e.stopPropagation();
            if (input.value.trim() !== '') {
                take();
            } else if (options.onEnter) {
                options.onEnter();
            }
        } else if (e.key === 'ArrowDown' && menu) {
            e.preventDefault();
            open(true);
        }
    });

    tags.addEventListener('click', function (e) {
        var remove = e.target.closest('.appt-reason-remove');
        if (remove && !remove.disabled) {
            var index = Number(remove.parentNode.getAttribute('data-index'));
            removeAt(index);
            focusTag(index);
        }
    });
    tags.addEventListener('keydown', function (e) {
        if (!e.target.classList.contains('appt-reason')) {
            return;
        }
        var index = Number(e.target.getAttribute('data-index'));
        if (e.key === 'Delete' || e.key === 'Backspace') {
            e.preventDefault();
            removeAt(index);
            focusTag(index);
        } else if (e.altKey && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
            e.preventDefault(); // not the browser's Back
            var rtl = doc.defaultView.getComputedStyle(root).direction === 'rtl';
            var to = index + ((e.key === 'ArrowRight') !== rtl ? 1 : -1);
            if (to >= 0 && to < reasons.length) {
                moveTo(index, to);
                focusTag(to);
            }
        }
    });

    var visibleRows = function () {
        return rows.filter(function (row) {
            return !row.button.hidden;
        });
    };
    var filter = function () {
        var wanted = search ? search.value.trim().toLowerCase() : '';
        rows.forEach(function (row) {
            row.button.hidden = wanted !== '' && row.search.indexOf(wanted) === -1;
        });
        menu.querySelectorAll('.appt-reasons-group').forEach(function (group) {
            group.hidden = !group.querySelector('.appt-reasons-choice:not([hidden])');
        });
        none.hidden = visibleRows().length > 0;
    };
    var outside = function (e) {
        if (!root.isConnected || menu.hidden) {
            doc.removeEventListener('mousedown', outside);
        } else if (!root.contains(e.target)) {
            open(false);
        }
    };
    // Fits the floating menu in the window: below the field when the whole menu fits there, else on
    // the side with more room. It stays on the side it opened on while reasons are picked.
    var place = function (opening) {
        if (options.onMenu || !menu || menu.hidden) {
            return;
        }
        if (opening && box.scrollIntoView) {
            box.scrollIntoView({block: 'nearest'}); // the field may be partly out of view
        }
        var margin = 8;
        var list = menu.querySelector('.appt-reasons-list');
        list.style.maxHeight = '';
        var field = root.getBoundingClientRect();
        var above = field.top - margin;
        var below = doc.documentElement.clientHeight - field.bottom - margin;
        if (opening) {
            root.classList.toggle('appt-reasons-above', menu.offsetHeight > below && above > below);
        }
        var room = (root.classList.contains('appt-reasons-above') ? above : below) - (menu.offsetHeight - list.offsetHeight);
        // Too little room even for a few rows: the page scrolls to the rest.
        var usual = parseFloat(doc.defaultView.getComputedStyle(list).maxHeight) || Infinity;
        list.style.maxHeight = room < usual ? Math.max(96, room) + 'px' : '';
    };
    var resized = function () {
        place(true);
    };
    var open = function (shown) {
        var turned = menu.hidden === shown;
        if (turned && shown && options.onMenu) {
            options.onMenu(true);
        }
        menu.hidden = !shown;
        toggle.setAttribute('aria-expanded', shown ? 'true' : 'false');
        doc.removeEventListener('mousedown', outside);
        doc.defaultView.removeEventListener('resize', resized);
        if (turned && !shown && options.onMenu) {
            options.onMenu(false);
        }
        if (shown) {
            if (!options.onMenu) {
                doc.addEventListener('mousedown', outside);
                doc.defaultView.addEventListener('resize', resized);
            }
            if (search) {
                search.value = '';
            }
            filter();
            place(true);
            (search || rows[0].button).focus();
        }
    };
    var pick = function (choice) {
        var picked = indexOf(choice.title) !== -1;
        if (input.value.trim() !== '' && !take()) { // typed first, so it comes first
            return;
        }
        if (picked) {
            removeAt(indexOf(choice.title));
        } else if (add([choice.title])) {
            changed();
        }
    };

    if (choices.length) {
        toggle = make('button', 'appt-reasons-toggle btn btn-outline-secondary dropdown-toggle', box);
        toggle.setAttribute('aria-label', text.choose || 'Choose reasons');
        toggle.setAttribute('aria-expanded', 'false');
        menu = make('div', 'appt-reasons-menu');
        menu.hidden = true;
        root.classList.toggle('appt-reasons-floating', !options.onMenu);
        root.insertBefore(menu, error);
        if (grouped) {
            search = make('input', 'appt-reasons-search', menu);
            search.autocomplete = 'off';
            search.placeholder = text.search || 'Search';
            search.setAttribute('aria-label', text.search || 'Search');
            search.addEventListener('input', filter);
        }
        var list = make('div', 'appt-reasons-list', menu);
        var groups = {};
        choices.forEach(function (choice) {
            var parent = list;
            if (grouped) {
                var name = String(choice.group || '');
                // '$' keeps a group named like an Object property apart from it.
                parent = groups['$' + name];
                if (!parent) {
                    parent = make('div', 'appt-reasons-group', list);
                    parent.setAttribute('role', 'group');
                    parent.setAttribute('aria-label', name);
                    make('div', 'appt-reasons-heading', parent).textContent = name;
                    groups['$' + name] = parent;
                }
            }
            var button = make('button', 'appt-reasons-choice', parent);
            icon('check', button);
            make('span', 'appt-reasons-choice-title', button).textContent = choice.title;
            if (choice.code) {
                make('span', 'appt-reasons-code', button).textContent = choice.code;
            }
            button.addEventListener('click', function () {
                pick(choice); // the menu stays open, to pick another
            });
            rows.push({
                button: button,
                choice: choice,
                search: [choice.title, choice.code || '', choice.group || ''].join('\n').toLowerCase()
            });
        });
        none = make('div', 'appt-reasons-none', menu);
        none.textContent = text.noMatch || 'No matches';
        none.hidden = true;
        toggle.addEventListener('click', function () {
            open(menu.hidden);
        });
        root.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !menu.hidden && !e.isComposing) {
                // Closes the menu only, not the dialog or the hover box.
                e.preventDefault();
                e.stopPropagation();
                open(false);
                input.focus();
            }
        });
        menu.addEventListener('keydown', function (e) {
            if (e.isComposing) {
                return;
            }
            var shown = visibleRows();
            var at = shown.findIndex(function (row) {
                return row.button === e.target;
            });
            if (e.key === 'ArrowDown' && shown.length) {
                e.preventDefault();
                shown[Math.min(at + 1, shown.length - 1)].button.focus();
            } else if (e.key === 'ArrowUp' && at >= 0) {
                e.preventDefault();
                (at === 0 ? (search || shown[0].button) : shown[at - 1].button).focus();
            } else if (e.key === 'Enter') {
                e.stopPropagation();
                if (e.target === search) {
                    e.preventDefault();
                    if (search.value.trim() !== '' && shown.length) {
                        pick(shown[0].choice);
                        search.select();
                    }
                }
            }
        });
    }

    draw();
    var Sortable = doc.defaultView.Sortable;
    var sortable = null;
    if (Sortable && !options.disabled) {
        sortable = Sortable.create(tags, {
            animation: 150,
            draggable: '.appt-reason',
            filter: '.appt-reason-remove',
            preventOnFilter: false,
            // Its own drag image: the browser's would be a drag the calendar could take for one of its own.
            forceFallback: true,
            fallbackTolerance: 3,
            ghostClass: 'appt-reason-placed',
            onEnd: function (e) {
                moveTo(e.oldDraggableIndex, e.newDraggableIndex);
            }
        });
    }

    return {
        value: value,
        set: function (next) {
            reasons = appointmentReasonsSplit(next);
            input.value = '';
            showError('');
            draw();
            changed();
        },
        focus: function () {
            input.focus();
        },
        close: function () {
            if (menu && !menu.hidden) {
                open(false);
                input.focus();
            }
        },
        destroy: function () {
            if (sortable) {
                sortable.destroy();
                sortable = null;
            }
        }
    };
}
