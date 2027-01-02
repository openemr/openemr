/**
 * Flow Board (interface/patient_tracker/patient_tracker.php):
 * - the Status and Room badges, and the Provider and Visit Type cells, open a menu of the
 *   values they can change to (with a search box when the list is long), and a choice is
 *   saved through patient_tracker.php (flb_change), then the board is redrawn;
 * - a click anywhere in such a cell (td.flb-cell) acts as a click on its badge, value or link;
 * - clicking a PID or Patient cell opens the patient's chart (topatient()), anywhere in the
 *   cell, as the name's own link does;
 * - clicking an Appt Date, Appt Time or Order cell (or a repeating appointment's badge, Provider
 *   or Visit Type, or a Visit List patient's Provider) opens the appointment dialog;
 * - a date or time the row above already shows is hidden, so each appears once;
 * - the To date is kept on or after the From date, and a change of dates, filters or the
 *   date range menu reloads the board in place;
 * - the filter menus and the date range menu are buttons that open the same kind of menu, over
 *   a hidden <select> that keeps the value (the board's scripts and the form read it);
 * - rows whose status or room changed since the last load flash once, and an empty board
 *   says so, with Clear filters when filters hide every row;
 * - messages show as toasts;
 * - the toolbar's buttons show or hide the filters, refresh, print and start kiosk mode, and
 *   Settings opens a box of where a patient opens, saved as it changes;
 * - in kiosk mode, an Exit kiosk button in the corner, faint until the pointer moves.
 *
 * window.flowBoardConfig (templates/patient_tracker/flow_board_script.html.twig):
 * { url, csrfToken, dateFormat, today (Y-m-d), firstDayOfWeek (0-6, 0 Sunday),
 *   settingsUrl, openPatientSettings: { newTab, newWindow } (user setting names),
 *   menus: { status: [{id, title}], room, category (visit types), provider: [...] },
 *   text: { menuLabel: { status, room, category, provider }, search, noMatch, failed, redrawFailed, loadFailed, retry, close, exitKiosk,
 *   noneMatch, noneForDates, clearFilters } }
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* exported flowBoardMarkRepeats, flowBoardDateKey, flowBoardKeepRange,
   flowBoardFormatDate, flowBoardDateRange, flowBoardMatchRange, flowBoardMarkChanges */

/**
 * Hides each Appt Date or Appt Time that is the same as in the shown row above, so a date
 * shows once per day and a time once per time. Rows hidden by the board's filters are skipped.
 */
function flowBoardMarkRepeats(root) {
    if (!root) {
        return;
    }
    var previous = [];
    root.querySelectorAll('tbody tr').forEach(function (row) {
        if (row.style.display === 'none') {
            return;
        }
        var keys = [];
        row.querySelectorAll('[data-flb-repeat]').forEach(function (cell, index) {
            var key = cell.getAttribute('data-flb-repeat');
            cell.classList.toggle('flb-repeat', key === previous[index]);
            keys.push(key);
        });
        previous = keys;
    });
}

/**
 * A date as typed in a date picker, as YYYYMMDD for comparing, or null when unreadable.
 * format is date_display_format: 0 Y-m-d, 1 m/d/Y, 2 d/m/Y.
 */
function flowBoardDateKey(value, format) {
    var parts = String(value || '').trim().split(/[-/.]/);
    if (parts.length !== 3) {
        return null;
    }
    var year, month, day;
    if (Number(format) === 1) {
        month = parts[0]; day = parts[1]; year = parts[2];
    } else if (Number(format) === 2) {
        day = parts[0]; month = parts[1]; year = parts[2];
    } else {
        year = parts[0]; month = parts[1]; day = parts[2];
    }
    if (!/^\d{4}$/.test(year) || !/^\d{1,2}$/.test(month) || !/^\d{1,2}$/.test(day)) {
        return null;
    }
    return year + month.padStart(2, '0') + day.padStart(2, '0');
}

/**
 * When the To date is before the From date, sets it to the From date. Returns whether it changed.
 */
function flowBoardKeepRange(fromInput, toInput, format) {
    var from = flowBoardDateKey(fromInput.value, format);
    var to = flowBoardDateKey(toInput.value, format);
    if (from === null || to === null || to >= from) {
        return false;
    }
    toInput.value = fromInput.value;
    return true;
}

/**
 * A YYYY-MM-DD or YYYYMMDD date as a UTC Date, so day arithmetic ignores daylight saving.
 */
function flowBoardUtcDate(value) {
    var digits = String(value).replace(/-/g, '');
    return new Date(Date.UTC(Number(digits.slice(0, 4)), Number(digits.slice(4, 6)) - 1, Number(digits.slice(6, 8))));
}

function flowBoardIsoDate(date) {
    return date.toISOString().slice(0, 10);
}

function flowBoardAddDays(date, days) {
    return new Date(date.getTime() + days * 86400000);
}

/**
 * A YYYY-MM-DD date as the date pickers show it (format as in flowBoardDateKey).
 */
function flowBoardFormatDate(iso, format) {
    var parts = iso.split('-');
    if (Number(format) === 1) {
        return parts[1] + '/' + parts[2] + '/' + parts[0];
    }
    if (Number(format) === 2) {
        return parts[2] + '/' + parts[1] + '/' + parts[0];
    }
    return iso;
}

/**
 * The From and To dates (YYYY-MM-DD) of a choice in the date range menu, or null.
 * today is YYYY-MM-DD; from and to are the current dates as YYYYMMDD, for Day before and
 * Day after; firstDay is the first day of the week (0 Sunday ... 6 Saturday).
 */
function flowBoardDateRange(choice, today, from, to, firstDay) {
    var day = flowBoardUtcDate(today);
    var weekStart = flowBoardAddDays(day, -((day.getUTCDay() - Number(firstDay) + 7) % 7));
    var year = day.getUTCFullYear();
    var month = day.getUTCMonth();
    function range(start, end) {
        return { from: flowBoardIsoDate(start), to: flowBoardIsoDate(end) };
    }
    function monthRange(offset) {
        return range(new Date(Date.UTC(year, month + offset, 1)), new Date(Date.UTC(year, month + offset + 1, 0)));
    }
    switch (choice) {
        case 'today':
            return range(day, day);
        case 'yesterday':
            return range(flowBoardAddDays(day, -1), flowBoardAddDays(day, -1));
        case 'tomorrow':
            return range(flowBoardAddDays(day, 1), flowBoardAddDays(day, 1));
        case 'dayBefore':
            return from ? range(flowBoardAddDays(flowBoardUtcDate(from), -1), flowBoardAddDays(flowBoardUtcDate(from), -1)) : null;
        case 'dayAfter':
            return to ? range(flowBoardAddDays(flowBoardUtcDate(to), 1), flowBoardAddDays(flowBoardUtcDate(to), 1)) : null;
        case 'thisWeek':
            return range(weekStart, flowBoardAddDays(weekStart, 6));
        case 'lastWeek':
            return range(flowBoardAddDays(weekStart, -7), flowBoardAddDays(weekStart, -1));
        case 'nextWeek':
            return range(flowBoardAddDays(weekStart, 7), flowBoardAddDays(weekStart, 13));
        case 'last7':
            return range(flowBoardAddDays(day, -6), day);
        case 'next7':
            return range(day, flowBoardAddDays(day, 6));
        case 'thisMonth':
            return monthRange(0);
        case 'lastMonth':
            return monthRange(-1);
        case 'nextMonth':
            return monthRange(1);
        default:
            return null;
    }
}

/**
 * The date range menu choice that gives these dates (YYYYMMDD), or '' for custom dates.
 * Day before and Day after depend on the dates themselves, so they never match.
 */
function flowBoardMatchRange(today, from, to, firstDay) {
    var choices = ['today', 'yesterday', 'tomorrow', 'thisWeek', 'lastWeek', 'nextWeek', 'last7', 'next7', 'thisMonth', 'lastMonth', 'nextMonth'];
    for (var i = 0; i < choices.length; i++) {
        var range = flowBoardDateRange(choices[i], today, null, null, firstDay);
        if (range.from.replace(/-/g, '') === from && range.to.replace(/-/g, '') === to) {
            return choices[i];
        }
    }
    return '';
}

/**
 * Marks with flb-changed each row whose status or room differs from previous (a map from
 * row key to what it showed, from the last call), and each new row. Returns the map for the
 * next call. With no previous map, nothing is marked.
 */
function flowBoardMarkChanges(root, previous) {
    var shown = {};
    root.querySelectorAll('tbody tr').forEach(function (row) {
        var cell = row.querySelector('[data-flb-eid]');
        if (!cell) {
            return;
        }
        var key = cell.getAttribute('data-flb-eid') + ' ' + cell.getAttribute('data-flb-date');
        var badges = Array.prototype.map.call(row.querySelectorAll('.flb-badge'), function (badge) {
            return badge.textContent.trim();
        });
        shown[key] = (row.getAttribute('data-apptstatus') || '') + '|' + badges.join('|');
        if (previous && previous[key] !== shown[key]) {
            row.classList.add('flb-changed');
        }
    });
    return shown;
}

(function () {
    var openMenu = null;

    function config() {
        return window.flowBoardConfig || { menus: {}, text: { menuLabel: {} } };
    }

    // A message at the bottom right that closes itself; in kiosk mode, inside the fullscreen table.
    // With actionLabel, it has a button that closes it and calls action.
    function toast(message, actionLabel, action) {
        var host = document.fullscreenElement || document.body;
        var box = host.querySelector('.flb-toasts');
        if (!box) {
            box = document.createElement('div');
            box.className = 'flb-toasts';
            box.setAttribute('aria-live', 'assertive');
            host.appendChild(box);
        }
        var item = document.createElement('div');
        item.className = 'toast show';
        item.setAttribute('role', 'alert');
        var body = document.createElement('div');
        body.className = 'toast-body d-flex align-items-start';
        var text = document.createElement('span');
        text.className = 'mr-2';
        text.textContent = message;
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'close ml-auto';
        close.setAttribute('aria-label', config().text.close || '');
        close.textContent = '\u00d7';
        close.addEventListener('click', function () {
            item.remove();
        });
        body.appendChild(text);
        if (actionLabel) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-link btn-sm p-0 mr-2 align-baseline';
            button.textContent = actionLabel;
            button.addEventListener('click', function () {
                item.remove();
                action();
            });
            body.appendChild(button);
        }
        body.appendChild(close);
        item.appendChild(body);
        box.appendChild(item);
        window.setTimeout(function () {
            item.remove();
        }, 8000);
    }

    function closeMenu(focusOpener) {
        if (!openMenu) {
            return;
        }
        var opener = openMenu.opener;
        openMenu.element.remove();
        opener.setAttribute('aria-expanded', 'false');
        openMenu = null;
        if (focusOpener && opener.isConnected) {
            opener.focus();
        }
    }

    // Saves still waiting for an answer, by eid and kind ("768 room").
    var pendingSaves = {};

    // The row data the board's filters read (refineMe() in patient_tracker.php), by kind.
    var ROW_FILTER_DATA = { status: 'apptstatus', category: 'apptcat', provider: 'provider' };

    // A redraw started after a save: if it fails, its message says the save was made.
    var redrawAfterSave = false;

    // The badges on the board now for an appointment's status, room, visit type or provider.
    // A redraw while a save is pending replaces the badge it started from.
    function badgesFor(eid, kind) {
        return Array.prototype.filter.call(document.querySelectorAll('[data-flb-choice]'), function (badge) {
            return badge.getAttribute('data-flb-eid') === eid && badge.getAttribute('data-flb-choice') === kind;
        });
    }

    // The badge, and any badge a redraw puts in its place, is disabled until its save is done,
    // so a second choice can't race the first.
    function save(badge, kind, value, title) {
        var settings = config();
        var eid = badge.getAttribute('data-flb-eid');
        var key = eid + ' ' + kind;
        var body = new URLSearchParams();
        body.set('flb_change', '1');
        body.set('csrf_token_form', settings.csrfToken);
        body.set('eid', eid);
        body.set(kind, value);
        // The date the board showed the appointment on (YYYYMMDD), so a change from a board
        // left open while the appointment moved to another date is refused.
        var row = badge.closest('tr');
        var dateCell = row ? row.querySelector('[data-flb-date]') : null;
        var date = dateCell ? dateCell.getAttribute('data-flb-date') : null;
        if (date) {
            body.set('date', date);
        }
        if (window.top && typeof window.top.restoreSession === 'function') {
            window.top.restoreSession();
        }
        pendingSaves[key] = true;
        badge.disabled = true;
        return fetch(settings.url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) {
                    var error = new Error('Flow Board change failed: ' + response.status);
                    // The reason, when the answer is JSON ({saved: false, reason}).
                    return (typeof response.json === 'function' ? response.json() : Promise.resolve(null))
                        .catch(function () {
                            return null;
                        })
                        .then(function (data) {
                            if (data && typeof data.reason === 'string') {
                                error.reason = data.reason;
                            }
                            throw error;
                        });
                }
                delete pendingSaves[key];
                // The badge, and the row's value the filters read, show what was saved even if
                // the redraw below fails.
                badgesFor(eid, kind).forEach(function (shown) {
                    shown.setAttribute('data-flb-value', value);
                    shown.textContent = value === '' ? '\u2013' : title;
                    shown.disabled = false;
                    var row = shown.closest('tr');
                    if (row && ROW_FILTER_DATA[kind]) {
                        row.setAttribute('data-' + ROW_FILTER_DATA[kind], value);
                        // jQuery's .data() keeps its own copy once read.
                        if (window.jQuery) {
                            window.jQuery(row).data(ROW_FILTER_DATA[kind], value);
                        }
                    }
                });
                // The filters see the new value now, even if the redraw below fails and the
                // table stays (refineMe() in patient_tracker.php). The change is saved by now,
                // so a display error here must not be reported as a failed save, nor stop the
                // redraw.
                if (ROW_FILTER_DATA[kind] && typeof window.refineMe === 'function') {
                    try {
                        window.refineMe();
                    } catch (error) {
                        console.error(error);
                    }
                }
                if (typeof window.refreshMe !== 'function') {
                    return;
                }
                // As the board's timer does: the new table replaces the old in place,
                // with no blank table and loading spinner. A failure is reported by
                // flowBoardLoadFailed(), once.
                redrawAfterSave = true;
                window.refreshMe(true);
            })
            .catch(function (error) {
                delete pendingSaves[key];
                badgesFor(eid, kind).forEach(function (shown) {
                    shown.disabled = false;
                });
                // Moved to another date since the board showed it: say so and show the board
                // as it now is. Not redrawAfterSave: nothing was saved.
                var changed = !!error && error.reason === 'changed';
                toast(changed && settings.text.changed ? settings.text.changed : settings.text.failed);
                if (changed && typeof window.refreshMe === 'function') {
                    window.refreshMe(true);
                }
            });
    }

    // Lists longer than this get a box to type in, which narrows the list.
    var SEARCH_AFTER = 10;

    function menuItems(menu) {
        return Array.prototype.slice.call(menu.querySelectorAll('.flb-menu-item:not([hidden])'));
    }

    // Under the badge's cell, or over it when there is no room below; kept inside the window.
    function placeMenu(menu, badge, fixed) {
        var anchor = (badge.closest('td') || badge).getBoundingClientRect();
        var left = badge.getBoundingClientRect().left;
        var width = menu.offsetWidth;
        var height = menu.offsetHeight;
        var top = anchor.bottom + 2;
        if (top + height > window.innerHeight && anchor.top - height - 2 > 0) {
            top = anchor.top - height - 2;
        }
        // Neither below nor above has room: as low as it fits, over the cell if need be.
        top = Math.max(4, Math.min(top, window.innerHeight - height - 4));
        left = Math.max(4, Math.min(left, window.innerWidth - width - 4));
        menu.style.position = fixed ? 'fixed' : 'absolute';
        menu.style.top = (top + (fixed ? 0 : window.scrollY)) + 'px';
        menu.style.left = (left + (fixed ? 0 : window.scrollX)) + 'px';
    }

    // A Status, Room, Provider or Visit Type badge's menu: a choice is saved.
    function badgeMenu(badge) {
        var kind = badge.getAttribute('data-flb-choice');
        var current = badge.getAttribute('data-flb-value');
        var settings = config();
        var options = settings.menus[kind] || [];
        return {
            label: settings.text.menuLabel[kind] || '',
            options: options,
            current: current,
            search: options.length > SEARCH_AFTER,
            choose: function (option) {
                if (String(option.id) !== current) {
                    save(badge, kind, String(option.id), option.title);
                }
            }
        };
    }

    // A filter or date range button's menu (templates/patient_tracker/menu_select.html.twig):
    // the choices of its hidden <select>, and a choice changes the select as picking it would.
    function selectMenu(button) {
        var select = document.getElementById(button.getAttribute('data-flb-select'));
        if (!select) {
            return null;
        }
        var options = Array.prototype.filter.call(select.options, function (option) {
            return !option.hidden;
        }).map(function (option) {
            return { id: option.value, title: option.textContent };
        });
        return {
            label: select.getAttribute('aria-label') || '',
            options: options,
            current: select.value,
            search: options.length > SEARCH_AFTER && !select.hasAttribute('data-flb-no-search'),
            fitOpener: true,
            choose: function (option) {
                if (option.id !== select.value) {
                    select.value = option.id;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        };
    }

    // Shows on a filter or date range button the choice its select has.
    function showSelected(select) {
        var button = select.id ? document.querySelector('[data-flb-select="' + select.id + '"]') : null;
        var text = button ? button.querySelector('.flb-select-text') : null;
        var option = select.options[select.selectedIndex];
        if (text) {
            text.textContent = option ? option.textContent : '';
        }
    }

    function showMenu(opener) {
        var spec = opener.hasAttribute('data-flb-select') ? selectMenu(opener) : badgeMenu(opener);
        if (!spec) {
            return;
        }
        var options = spec.options;
        var current = spec.current;
        var label = spec.label;
        var settings = config();

        var menu = document.createElement('div');
        menu.className = 'flb-menu';
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', label);
        var header = document.createElement('div');
        header.className = 'flb-menu-header';
        header.textContent = label;
        menu.appendChild(header);

        var search = null;
        if (spec.search) {
            search = document.createElement('input');
            search.type = 'search';
            search.className = 'form-control form-control-sm flb-menu-search';
            search.setAttribute('aria-label', settings.text.search || '');
            search.placeholder = settings.text.search || '';
            search.autocomplete = 'off';
            menu.appendChild(search);
        }

        var list = document.createElement('div');
        list.className = 'flb-menu-list';
        options.forEach(function (option) {
            var item = document.createElement('button');
            var isCurrent = String(option.id) === current;
            item.type = 'button';
            item.className = 'flb-menu-item' + (isCurrent ? ' active' : '');
            item.setAttribute('role', 'menuitemradio');
            item.setAttribute('aria-checked', isCurrent ? 'true' : 'false');
            var check = document.createElement('i');
            check.className = 'fa fa-check flb-menu-check';
            check.setAttribute('aria-hidden', 'true');
            var text = document.createElement('span');
            text.textContent = option.title;
            item.appendChild(check);
            item.appendChild(text);
            item.addEventListener('click', function () {
                closeMenu(true);
                spec.choose(option);
            });
            list.appendChild(item);
        });
        menu.appendChild(list);

        var empty = document.createElement('div');
        empty.className = 'flb-menu-empty';
        empty.textContent = settings.text.noMatch || '';
        empty.hidden = true;
        menu.appendChild(empty);

        if (search) {
            search.addEventListener('input', function () {
                var words = search.value.trim().toLowerCase();
                list.querySelectorAll('.flb-menu-item').forEach(function (item) {
                    item.hidden = words !== '' && item.textContent.toLowerCase().indexOf(words) === -1;
                });
                empty.hidden = menuItems(list).length > 0;
            });
            search.addEventListener('keydown', function (event) {
                var shown = menuItems(list);
                if (event.key === 'Enter' && shown.length) {
                    event.preventDefault();
                    shown[0].click();
                } else if (event.key === 'ArrowDown' && shown.length) {
                    event.preventDefault();
                    shown[0].focus();
                }
            });
        }

        // In kiosk mode the table is fullscreen, and only what is inside it shows.
        var host = document.fullscreenElement || document.body;
        if (spec.fitOpener) {
            // At least as wide as the button it opens from (.flb-menu's min-width).
            menu.style.setProperty('--flb-menu-opener-width', opener.offsetWidth + 'px');
        }
        host.appendChild(menu);
        placeMenu(menu, opener, host !== document.body);
        opener.setAttribute('aria-expanded', 'true');
        openMenu = { element: menu, opener: opener };
        var active = list.querySelector('.active');
        if (active) {
            // The current value in the middle of a long list.
            list.scrollTop = active.offsetTop - list.offsetTop - (list.clientHeight - active.offsetHeight) / 2;
        }
        var first = search || active || list.querySelector('.flb-menu-item');
        if (first) {
            first.focus();
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target || (openMenu && openMenu.element.contains(target))) {
            return;
        }
        var badge = target.closest('[data-flb-choice], [data-flb-select]');
        // A click anywhere in a cell does what a click on its badge, value or link does.
        var actionCell = badge ? null : target.closest('td.flb-cell');
        if (actionCell && !target.closest('a, button, input, select, label')) {
            var control = actionCell.querySelector('[data-flb-choice], .flb-appt, a');
            if (control) {
                control.click();
                return;
            }
        }
        var wasOpen = openMenu && openMenu.opener === badge;
        closeMenu(false);
        if (badge) {
            if (!wasOpen) {
                showMenu(badge);
            }
            return;
        }
        var chart = target.closest('.flb-chart');
        if (chart && !target.closest('a') && typeof window.topatient === 'function') {
            window.topatient(chart.getAttribute('data-flb-pid'), chart.getAttribute('data-flb-enc'));
            return;
        }
        var cell = target.closest('.flb-appt');
        if (cell && typeof window.calendarpopup === 'function') {
            window.calendarpopup(cell.getAttribute('data-flb-eid'), cell.getAttribute('data-flb-date'));
        }
    });

    document.addEventListener('keydown', function (event) {
        if (!openMenu) {
            return;
        }
        var items = menuItems(openMenu.element);
        var index = items.indexOf(document.activeElement);
        var search = openMenu.element.querySelector('.flb-menu-search');
        if (event.key === 'Escape') {
            event.preventDefault();
            closeMenu(true);
        } else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && index !== -1) {
            // Only while focus is in the menu; elsewhere the keys keep their own meaning.
            event.preventDefault();
            var step = event.key === 'ArrowDown' ? 1 : -1;
            // Up from the first item goes back to the search box, when there is one.
            var next = search && index === 0 && step === -1 ? search : items[(index + step + items.length) % items.length];
            if (next) {
                next.focus();
            }
        }
    });

    function dateKeys() {
        var from = document.getElementById('form_from_date');
        var to = document.getElementById('form_to_date');
        if (!from || !to) {
            return null;
        }
        var format = config().dateFormat;
        return { from: flowBoardDateKey(from.value, format), to: flowBoardDateKey(to.value, format) };
    }

    // Shows in the date range menu the choice that gives the current dates, if any.
    function showRangeChoice() {
        var menu = document.getElementById('flb_date_range');
        var keys = dateKeys();
        if (!menu || !keys || !keys.from || !keys.to) {
            return;
        }
        var settings = config();
        menu.value = flowBoardMatchRange(today(), keys.from, keys.to, settings.firstDayOfWeek);
        showSelected(menu);
    }

    // The server's date: from the newest table (table_head.html.twig), else from when the page
    // loaded. A board left open overnight gets the new date with its next redraw.
    function today() {
        var head = document.querySelector('[data-flb-today]');
        return head ? head.getAttribute('data-flb-today') : config().today;
    }

    // The dates the board shows, so a change event that changed nothing doesn't reload it.
    var loadedDates = null;
    var reloadTimer = null;

    // A reload the user asked for (new dates or filters, Refresh, Retry) shows a new set of
    // rows, so none of them flash as changed.
    function reload(delay) {
        window.clearTimeout(reloadTimer);
        reloadTimer = window.setTimeout(function () {
            // Here, when the new load is sent, and not before the delay: a timer redraw of the
            // old view answered meanwhile would become the baseline for the new one. Once the
            // new load is sent, the board draws no older answer.
            shownRows = null;
            var keys = dateKeys();
            if (keys) {
                loadedDates = keys.from + keys.to;
            }
            if (typeof window.refreshMe === 'function') {
                window.refreshMe(false, true);
            }
        }, delay);
    }

    function onDateChange() {
        var from = document.getElementById('form_from_date');
        var to = document.getElementById('form_to_date');
        if (!from || !to) {
            return;
        }
        flowBoardKeepRange(from, to, config().dateFormat);
        showRangeChoice();
        var keys = dateKeys();
        if (keys.from && keys.to && keys.from + keys.to !== loadedDates) {
            reload(250);
        }
    }

    function setDates(range) {
        var format = config().dateFormat;
        document.getElementById('form_from_date').value = flowBoardFormatDate(range.from, format);
        document.getElementById('form_to_date').value = flowBoardFormatDate(range.to, format);
        onDateChange();
    }

    function filterFields() {
        return ['form_patient_id', 'form_patient_name', 'form_apptcat', 'form_apptstatus', 'form_facility', 'form_provider']
            .map(function (id) {
                return document.getElementById(id);
            })
            .filter(Boolean);
    }

    function filtersActive() {
        return filterFields().some(function (field) {
            return field.value !== '';
        });
    }

    function clearFilters() {
        filterFields().forEach(function (field) {
            field.value = '';
            if (field.tagName === 'SELECT') {
                showSelected(field);
            }
        });
        if (typeof window.refineMe === 'function') {
            window.refineMe();
        }
        reload(0);
    }

    // Announces to screen readers what showEmpty() shows. The region is in the page from the start
    // (flow_board_script.html.twig) and sits outside the board, so a redraw doesn't replace it;
    // it is made here only on a page without it.
    function announce(message) {
        var region = document.getElementById('flb_status');
        if (!region) {
            region = document.createElement('div');
            region.id = 'flb_status';
            region.className = 'sr-only';
            region.setAttribute('role', 'status');
            region.setAttribute('aria-live', 'polite');
            document.body.appendChild(region);
        }
        if (region.textContent !== message) {
            region.textContent = message;
        }
    }

    // When no row is shown: says so below the table, with Clear filters when filters hide rows.
    function showEmpty(root) {
        var table = root.querySelector('table');
        var message = root.querySelector('.flb-empty');
        if (!table) {
            return;
        }
        var shown = Array.prototype.some.call(table.querySelectorAll('tbody tr'), function (row) {
            return row.style.display !== 'none';
        });
        if (shown) {
            if (message) {
                message.remove();
            }
            announce('');
            return;
        }
        var text = config().text;
        if (!message) {
            message = document.createElement('div');
            message.className = 'flb-empty text-center text-muted p-3';
            table.parentNode.insertAdjacentElement('afterend', message);
        }
        message.textContent = filtersActive() ? text.noneMatch + ' ' : text.noneForDates;
        announce(filtersActive() ? text.noneMatch : text.noneForDates);
        if (filtersActive()) {
            var clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'btn btn-link btn-sm p-0 align-baseline flb-clear-filters';
            clear.textContent = text.clearFilters;
            message.appendChild(clear);
        }
    }

    // The Settings box floats over the page under its button, and closes when the pointer leaves
    // it or its button, on Escape, or on a click elsewhere.
    function showSettings(show) {
        var box = document.getElementById('flb_settings');
        var button = document.querySelector('[data-flb-action="settings"]');
        if (!box || !button || box.hidden === !show) {
            return;
        }
        box.hidden = !show;
        button.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (show) {
            var choice = box.querySelector('input:checked') || box.querySelector('input');
            if (choice) {
                choice.focus();
            }
        }
    }

    // Choices of where a patient opens, saved in the order they were made.
    var openPatientSaves = Promise.resolve();

    // A choice of where a patient opens is saved at once, as two user settings
    // (library/ajax/user_settings.php): one for a new tab, one for a new window. They are saved
    // one after the other, the one being turned off first, so a failure part way leaves at
    // most one on, never both. A choice made while an earlier one is still saving waits for
    // it, so their requests can't interleave and the last choice is the one saved.
    function saveOpenPatient(value) {
        var settings = config();
        var choices = ['newTab', 'newWindow'].sort(function (a, b) {
            return (a === value) - (b === value);
        });
        openPatientSaves = openPatientSaves.then(function () {
            if (window.top && typeof window.top.restoreSession === 'function') {
                window.top.restoreSession();
            }
            return choices.reduce(function (previous, choice) {
                return previous.then(function () {
                    var body = new URLSearchParams();
                    body.set('csrf_token_form', settings.csrfToken);
                    body.set('target', settings.openPatientSettings[choice]);
                    body.set('setting', value === choice ? 'checked' : ' ');
                    return fetch(settings.settingsUrl, { method: 'POST', body: body, credentials: 'same-origin' })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('Flow Board setting not saved: ' + response.status);
                            }
                        });
                });
            }, Promise.resolve());
        }).catch(function () {
            // The next choice still saves; this one's failure is only reported.
            toast(settings.text.failed);
        });
        return openPatientSaves;
    }

    function settingsHostOf(node) {
        return node instanceof Element ? node.closest('.flb-settings-host') : null;
    }

    // The pointer left the box and its button.
    document.addEventListener('mouseout', function (event) {
        var host = settingsHostOf(event.target);
        if (host && !(event.relatedTarget instanceof Node && host.contains(event.relatedTarget))) {
            showSettings(false);
        }
    });

    // Keyboard users tabbing out close it too. A click on a label moves focus off the box for a
    // moment, so it stays open while the pointer is over it.
    document.addEventListener('focusout', function (event) {
        var host = settingsHostOf(event.target);
        if (!host) {
            return;
        }
        window.setTimeout(function () {
            if (!host.contains(document.activeElement) && !host.matches(':hover')) {
                showSettings(false);
            }
        }, 0);
    });

    document.addEventListener('keydown', function (event) {
        var box = document.getElementById('flb_settings');
        if (event.key === 'Escape' && box && !box.hidden) {
            showSettings(false);
            var button = document.querySelector('[data-flb-action="settings"]');
            if (button) {
                button.focus();
            }
        }
    });

    // The toolbar (templates/patient_tracker/toolbar.html.twig) calls the board's own functions.
    var actions = {
        filters: 'toggleSelectors',
        print: 'print_FLB',
        kiosk: 'kiosk_FLB'
    };

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (!target.closest('.flb-settings-host')) {
            showSettings(false);
        }
        if (target.closest('#flb_clear_filters, .flb-clear-filters')) {
            clearFilters();
            return;
        }
        var button = target.closest('[data-flb-action]');
        if (!button) {
            return;
        }
        var action = button.getAttribute('data-flb-action');
        if (action === 'settings') {
            showSettings(document.getElementById('flb_settings').hidden);
        } else if (action === 'refresh') {
            reload(0);
        } else if (actions[action] && typeof window[actions[action]] === 'function') {
            window[actions[action]]();
        }
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target) {
            return;
        }
        if (target.name === 'flb_open_patient') {
            saveOpenPatient(target.value);
        } else if (target.id === 'flb_date_range') {
            var keys = dateKeys();
            var settings = config();
            var range = keys && flowBoardDateRange(target.value, today(), keys.from, keys.to, settings.firstDayOfWeek);
            if (range) {
                setDates(range);
            }
        } else if (/^form_(apptcat|apptstatus|facility|provider)$/.test(target.id)) {
            // The board loads only the rows these filters allow, so load again for the new ones.
            reload(0);
        }
    });

    // A menu placed under its badge would stay put while the table scrolls.
    document.addEventListener('scroll', function (event) {
        if (openMenu && !(event.target instanceof Node && openMenu.element.contains(event.target))) {
            closeMenu(false);
        }
    }, true);

    // The date picker reports a pick through jQuery, which native listeners don't see.
    if (window.jQuery) {
        window.jQuery(document).on('change', '#form_from_date, #form_to_date', onDateChange);
    } else {
        document.addEventListener('change', function (event) {
            if (event.target && (event.target.id === 'form_from_date' || event.target.id === 'form_to_date')) {
                onDateChange();
            }
        });
    }

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target && target.tagName === 'SELECT') {
            showSelected(target);
        }
    });

    // Called by the board's refreshMe() when the newest load fails. After a save, the message
    // says the save was made.
    window.flowBoardLoadFailed = function () {
        var text = config().text;
        var message = redrawAfterSave ? text.redrawFailed : text.loadFailed;
        redrawAfterSave = false;
        toast(message, text.retry, function () {
            reload(0);
        });
    };

    // Kiosk mode shows the board full screen, where the toolbar isn't; this button leaves it.
    // On a display nobody is using it fades, and shows again when the pointer moves or the
    // screen is touched.
    var kioskIdleTimer = null;

    function kioskButton() {
        var host = document.fullscreenElement;
        var button = document.querySelector('.flb-kiosk-exit');
        if (!host) {
            if (button) {
                button.remove();
            }
            return;
        }
        if (button && host.contains(button)) {
            return;
        }
        if (button) {
            button.remove();
        }
        var label = config().text.exitKiosk || '';
        button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-dark btn-sm flb-kiosk-exit';
        button.title = label;
        button.setAttribute('aria-label', label);
        var icon = document.createElement('i');
        icon.className = 'fa fa-compress mr-1';
        icon.setAttribute('aria-hidden', 'true');
        button.appendChild(icon);
        button.appendChild(document.createTextNode(label));
        button.addEventListener('click', function () {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            }
        });
        host.appendChild(button);
        wakeKioskButton();
    }

    function wakeKioskButton() {
        var button = document.querySelector('.flb-kiosk-exit');
        if (!button) {
            return;
        }
        button.classList.remove('flb-kiosk-idle');
        window.clearTimeout(kioskIdleTimer);
        kioskIdleTimer = window.setTimeout(function () {
            button.classList.add('flb-kiosk-idle');
        }, 3000);
    }

    document.addEventListener('fullscreenchange', kioskButton);
    ['mousemove', 'touchstart', 'keydown'].forEach(function (type) {
        document.addEventListener(type, wakeKioskButton, { passive: true });
    });

    var shownRows = null;
    var lastBody = null;

    // Called by the board's refineMe() after each redraw or filter change.
    window.flowBoardRedrawn = function (root) {
        // A redraw replaces the badge an open menu belongs to.
        if (openMenu && !openMenu.opener.isConnected) {
            closeMenu(false);
        }
        if (!root) {
            return;
        }
        flowBoardMarkRepeats(root);
        // A badge whose save is still pending stays disabled in the new table.
        Object.keys(pendingSaves).forEach(function (key) {
            var parts = key.split(' ');
            badgesFor(parts[0], parts[1]).forEach(function (badge) {
                badge.disabled = true;
            });
        });
        // A redraw in kiosk mode replaces the board, and the button with it.
        kioskButton();
        var body = root.querySelector('tbody');
        if (body && body !== lastBody) {
            // A new table: flash what changed since the last one.
            lastBody = body;
            redrawAfterSave = false;
            // Today may have changed since the page loaded (a board left open overnight), so
            // the date range menu matches the dates against the new table's today.
            showRangeChoice();
            shownRows = flowBoardMarkChanges(root, shownRows);
        }
        showEmpty(root);
    };

    var keys = dateKeys();
    if (keys) {
        loadedDates = keys.from + keys.to;
    }
    showRangeChoice();
})();
