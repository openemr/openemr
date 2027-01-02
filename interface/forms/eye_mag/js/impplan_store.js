/**
 * forms/eye_mag/js/impplan_store.js
 *
 * Saves the eye form's Impression/Plan list (obj.IMPPLAN_items).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

var IMPPLAN_edits = 0;          // bumped by every local Impression/Plan change
var IMPPLAN_typing_timer = null;
var IMPPLAN_save_active = false;
var IMPPLAN_save_pending = null;
var IMPPLAN_redraw_owed = false; // a redraw was asked for and no current reply has done it yet
var IMPPLAN_load_gen = 0;        // bumped by each reload of the stored list
var IMPPLAN_loading = false;     // a reload is out: no Impression/Plan saves until it lands
var IMPPLAN_save_typed = false;  // the next store_IMPPLAN() call comes from typing
var IMPPLAN_load_failed = false; // the reload failed: the area stays read-only
var IMPPLAN_idle_waiters = [];   // IMPPLAN_after_saves() callbacks waiting for the saves to finish
var IMPPLAN_save_failed = false;  // the last save did not store the list; cleared when one does

function IMPPLAN_xl(msg) {
    return typeof xl === 'function' ? xl(msg) : msg;
}

/*
 * A line of text above the Impression/Plan items (id), or none if text is ''.
 */
function IMPPLAN_message(id, text) {
    $('#' + id).remove();
    if (text === '') return;
    $('<div class="text-danger font-weight-bold"></div>').attr('id', id).text(text).insertBefore('#IMPPLAN_text');
}

/*
 * False while the chart is READ-ONLY (released, or opened while another user
 * has it): the Impression/Plan is not changed or saved then.
 */
function IMPPLAN_chart_active() {
    return $('#chart_status').val() !== 'off';
}

/*
 * While the stored list loads after a takeover, nothing entered in the
 * Impression/Plan area could be kept, so the area is read-only. state is
 * 'loading', 'failed' (stays read-only until the form is reloaded), or ''.
 * The area is also read-only while the chart is.
 */
function IMPPLAN_set_locked(state) {
    var locked = state !== '' || !IMPPLAN_chart_active();
    $('#IMP').prop('readonly', locked);
    $('#IMPPLAN_zone').find('textarea').prop('readonly', locked);
    $('#IMPPLAN_zone').find('[contenteditable]').attr('contenteditable', locked ? 'false' : 'true');
    $('#IMPPLAN_zone, #IMPPLAN_text').css({'pointer-events': locked ? 'none' : '', 'opacity': state !== '' ? '0.6' : ''});
    IMPPLAN_load_failed = state === 'failed';
    var text = '';
    if (state === 'loading') {
        text = IMPPLAN_xl('Loading the Impression/Plan...');
    } else if (state === 'failed') {
        text = IMPPLAN_xl('The Impression/Plan could not be loaded. Reload the form before changing it.');
    }
    IMPPLAN_message('IMPPLAN_lock_msg', text);
}

/*
 * Puts the area's read-only state back after the chart state changes or the
 * area is redrawn (a redraw makes new, editable boxes).
 */
function IMPPLAN_refresh_lock() {
    IMPPLAN_set_locked(IMPPLAN_load_failed ? 'failed' : (IMPPLAN_loading ? 'loading' : ''));
}

/*
 * True while the stored list is loading or the chart is READ-ONLY: a change to the Impression/Plan made
 * now would be lost, so the caller makes none. say: tell the user (for a click
 * or a drop; typing is already blocked by the read-only area).
 */
function IMPPLAN_busy(say) {
    if (!IMPPLAN_loading && IMPPLAN_chart_active()) return false;
    if (say) {
        var msg = 'The Impression/Plan is still loading. Try again in a moment.';
        if (!IMPPLAN_loading) {
            msg = 'This chart is READ-ONLY.';
        } else if (IMPPLAN_load_failed) {
            msg = 'The Impression/Plan could not be loaded. Reload the form before changing it.';
        }
        window.alert(IMPPLAN_xl(msg));
    }
    return true;
}

/*
 * The reply to a save stored fewer items than were sent: an item has the same
 * title and plan start as another, and only the first of them is stored.
 * Shown until a save stores the whole list.
 */
function IMPPLAN_collision_notice(show) {
    IMPPLAN_message('IMPPLAN_collision_msg', show
        ? IMPPLAN_xl('Two Impression/Plan items have the same title and plan start, so only one of them is saved. Change the title or plan of one.')
        : '');
}

function store_IMPPLAN(storage,nodisplay) {
    var typed = IMPPLAN_save_typed;
    IMPPLAN_save_typed = false;
    if (typeof storage === "undefined") return;
    // Until the stored list has loaded, the page's list may be empty or old, and
    // saving it would replace what is stored.
    if (IMPPLAN_loading || !IMPPLAN_chart_active()) return;
    // One save at a time, oldest first: the server replaces the whole list on
    // each save, so two in flight can land out of order. A newer list replaces
    // a queued one.
    if (typeof nodisplay === "undefined") IMPPLAN_redraw_owed = true;
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = null;
    IMPPLAN_edits++;
    IMPPLAN_save_pending = {parameter: JSON.stringify(storage), count: storage.length, edits: IMPPLAN_edits, typed: typed};
    if (IMPPLAN_save_active) return;
    send_IMPPLAN();
}

function IMPPLAN_save_data(parameter) {
    return {
        parameter     : parameter,
        action        : 'store_IMPPLAN',
        pid           : $('#pid').val(),
        form_id       : $('#form_id').val(),
        encounter     : $('#encounter').val(),
        uniqueID      : $('#uniqueID').val(),
        csrf_token_form : ($('input[name="csrf_token_form"]').first().val() || '')
    };
}

function send_IMPPLAN() {
    if (IMPPLAN_save_pending === null) {
        IMPPLAN_run_idle();
        return;
    }
    var pending = IMPPLAN_save_pending;
    IMPPLAN_save_pending = null;
    IMPPLAN_save_active = true;
    top.restoreSession();
    $.ajax({
           type         : 'POST',
           url          : "../../forms/eye_mag/save.php?mode=update&store_IMPPLAN",
           dataType     : 'json',
           data         : IMPPLAN_save_data(pending.parameter)
           }).done(function(result) {
                   // Edits made since this save was sent are newer than its reply.
                   if (IMPPLAN_save_pending !== null || pending.edits !== IMPPLAN_edits) return;
                   IMPPLAN_save_failed = false;
                   // The table keeps one row per title and plan start (INSERT IGNORE), so a
                   // reply can be short a row the user still has, e.g. while a plan being
                   // typed briefly matches another item's. Keep the user's list; the next
                   // save stores the row again.
                   var whole = Array.isArray(result) && result.length >= pending.count;
                   // Typing pauses get the notice too: the page may be closed before
                   // a finished save shows the alert.
                   IMPPLAN_collision_notice(!whole);
                   if (whole) {
                       obj.IMPPLAN_items = result;
                   } else if (!pending.typed) {
                       // A save the user finished, not a pause in typing: the collision is
                       // real, and the extra item would be gone when the chart is reopened.
                       window.alert(IMPPLAN_xl('An Impression/Plan item has the same title and plan start as another, so only one of them is saved. Change its title or plan.'));
                   }
                   if (!IMPPLAN_redraw_owed) {
                       build_IMPPLAN(obj.IMPPLAN_items, '1');
                       return;
                   }
                   IMPPLAN_redraw_owed = false;
                   // The redraw replaces the field the user may be in; put the cursor back.
                   var active = document.activeElement;
                   var activeId = $(active).closest('#IMPPLAN_zone').length > 0 ? active.id : '';
                   var selStart = (activeId && typeof active.selectionStart === 'number') ? active.selectionStart : null;
                   var selEnd = (selStart !== null) ? active.selectionEnd : null;
                   build_IMPPLAN(obj.IMPPLAN_items);
                   IMPPLAN_refresh_lock();
                   var again = activeId ? document.getElementById(activeId) : null;
                   if (again) {
                       again.focus();
                       if (selStart !== null && typeof again.setSelectionRange === 'function') {
                           again.setSelectionRange(selStart, selEnd);
                       }
                   }
           }).fail(function(xhr) {
                   IMPPLAN_save_failed = true;
                   // Another user holds the form. The reply is plain text, not JSON, so it lands here.
                   if (xhr.responseText === 'Code 400') {
                       // Drop a queued list: the server would refuse it too.
                       IMPPLAN_save_pending = null;
                       // Another refused save may have made the chart READ-ONLY already.
                       if (IMPPLAN_chart_active()) code_400();
                   }
           }).always(function() {
                   IMPPLAN_save_active = false;
                   send_IMPPLAN();
           });
}

/*
 * Runs done(saved) once every Impression/Plan edit has been sent and answered:
 * a plan still waiting for a pause in typing goes out now, and so does the list
 * if the last save failed. saved is false if the list is still not stored. The
 * Report and Fax build their PDF from the stored list, so they wait for this.
 */
function IMPPLAN_after_saves(done) {
    if (IMPPLAN_typing_timer !== null || (IMPPLAN_save_failed && !IMPPLAN_save_active && IMPPLAN_save_pending === null)) {
        clearTimeout(IMPPLAN_typing_timer);
        IMPPLAN_typing_timer = null;
        IMPPLAN_save_typed = true;
        store_IMPPLAN(obj.IMPPLAN_items, '1');
    }
    IMPPLAN_idle_waiters.push(done);
    if (!IMPPLAN_save_active && IMPPLAN_save_pending === null) IMPPLAN_run_idle();
}

function IMPPLAN_run_idle() {
    var waiters = IMPPLAN_idle_waiters;
    var saved = !IMPPLAN_save_failed;
    IMPPLAN_idle_waiters = [];
    waiters.forEach(function(done) { done(saved); });
}

/*
 * The menu's Report and the Fax buttons. The server builds the PDF from the
 * stored Impression/Plan, so a plan edit still being saved is sent and answered
 * first; create_task_now() in eye_base.php makes the task.
 */
function create_task(to_id, task, to_type) {
    IMPPLAN_after_saves(function(saved) {
        if (!saved) {
            window.alert(IMPPLAN_xl('The Impression/Plan could not be saved, so the report was not made. Try again.'));
            return;
        }
        create_task_now(to_id, task, to_type);
    });
}

/*
 * Keeps the page's copy of a plan current while the user types, and saves it
 * once they pause, so a plan is not lost if the area is redrawn before it blurs.
 * Leaving the plan box saves it at once (its change handler).
 */
function plan_typed_IMPPLAN(item, text) {
    if (IMPPLAN_busy(false) || !obj.IMPPLAN_items || !obj.IMPPLAN_items[item]) return;
    obj.IMPPLAN_items[item].plan = text;
    IMPPLAN_edits++;
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = setTimeout(function() {
        IMPPLAN_typing_timer = null;
        IMPPLAN_save_typed = true;
        store_IMPPLAN(obj.IMPPLAN_items, '1');
    }, 1500);
}

/*
 * After this page takes the form over from another user, its list may be older
 * than what that user saved. Drop it, and anything queued from before, and load
 * the stored list, so the next save doesn't write the old list back. No
 * Impression/Plan save goes out until that load lands (or ever, if it fails),
 * and the area is read-only until then.
 */
function reload_IMPPLAN() {
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = null;
    IMPPLAN_save_pending = null;
    IMPPLAN_edits++;        // a reply still on its way is older than the reload
    IMPPLAN_load_gen++;     // so is a refresh sent before now
    IMPPLAN_loading = true;
    IMPPLAN_set_locked('loading');
    if (obj) obj.IMPPLAN_items = undefined;
    refresh_page();
}

/*
 * populate_form()'s Impression/Plan part. localImpPlan is the page's list from
 * before the reply (null if it had none); gen is the reload number the refresh
 * was sent under (undefined for other replies).
 * Only store_IMPPLAN writes the Impression/Plan, so once this page has a list it
 * is the current one: a reply to another save can carry rows read before a
 * pending Impression/Plan save landed, and redrawing the area would also throw
 * away a plan the user is still typing.
 */
function loaded_IMPPLAN(localImpPlan, gen) {
    if (IMPPLAN_loading) {
        // Only the reload's own reply ends a takeover reload; any other reply
        // (an exam autosave, an older refresh) leaves the list and the gate alone.
        if (gen === IMPPLAN_load_gen) {
            IMPPLAN_loading = false;
            build_IMPPLAN(obj.IMPPLAN_items);
            // Editable again, unless the chart was made READ-ONLY meanwhile.
            IMPPLAN_set_locked('');
            // A New Dx typed and left during the load waited in its box: add it now.
            if ($('#IMP').val() !== '' && document.activeElement !== document.getElementById('IMP')) {
                $('#IMP').trigger('blur');
            }
        } else {
            obj.IMPPLAN_items = (localImpPlan !== null) ? localImpPlan : undefined;
        }
        return;
    }
    var current = (typeof gen === 'undefined') || gen === IMPPLAN_load_gen;
    if (current && localImpPlan === null) {
        // First load: take the stored list.
        build_IMPPLAN(obj.IMPPLAN_items);
        IMPPLAN_refresh_lock();
        return;
    }
    // Keep the page's list; a refresh sent before a reload never replaces it.
    obj.IMPPLAN_items = (localImpPlan !== null) ? localImpPlan : undefined;
    if (localImpPlan !== null) build_IMPPLAN(obj.IMPPLAN_items, '1'); // coding lists only
}

/*
 * refresh_page()'s request failed. If it was the takeover reload, the stored
 * list is still unknown: keep the area read-only and say so.
 */
function load_failed_IMPPLAN(gen) {
    if (IMPPLAN_loading && gen === IMPPLAN_load_gen) IMPPLAN_set_locked('failed');
}

/*
 * The page is going away (tab closed, form left) with a plan typed but not yet
 * sent: send the newest list. Not while a save is in flight: the beacon could
 * reach the server first and the older save would then replace it.
 */
window.addEventListener('pagehide', function() {
    var unsent = (IMPPLAN_typing_timer !== null) || (IMPPLAN_save_pending !== null);
    if (!unsent || IMPPLAN_save_active || IMPPLAN_busy(false) || !obj || !Array.isArray(obj.IMPPLAN_items)) return;
    if (typeof navigator.sendBeacon !== 'function') return;
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = null;
    IMPPLAN_save_pending = null;
    navigator.sendBeacon(
        "../../forms/eye_mag/save.php?mode=update&store_IMPPLAN",
        new URLSearchParams(IMPPLAN_save_data(JSON.stringify(obj.IMPPLAN_items)))
    );
});

var autosave_failure_shown = false;

/*
 * Every request the page sends to save.php reports here, so no kind of save fails silently. A failed
 * save alerts the user once, until a later save works: the page saves on every edit, and each save
 * of a page left open on another patient's chart fails. The issue popup loads this file too, for its
 * own saves.
 */
function autosave_settled(xhr, settings, worked) {
    // Preferences and copies from a prior visit have no mode or id here, and store nothing in the exam.
    if (!/\/eye_mag\/save\.php\?(.*&)?(mode=update|id=)/.test(settings.url)) return;
    // Another user holds the form. The caller says so, and nothing was saved.
    if (xhr.responseText === 'Code 400') return;
    if (worked) {
        autosave_failure_shown = false;
    } else {
        autosave_failed();
    }
}

$(document).on('ajaxSuccess', function(event, xhr, settings) {
    autosave_settled(xhr, settings, true);
}).on('ajaxError', function(event, xhr, settings) {
    autosave_settled(xhr, settings, false);
});

function autosave_failed() {
    if (autosave_failure_shown) return;
    autosave_failure_shown = true;
    window.alert(IMPPLAN_xl("This eye exam could not be saved, so your recent changes are not saved. If you opened another patient's chart, reopen this patient before you continue."));
}
