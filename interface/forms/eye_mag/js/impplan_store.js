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

function store_IMPPLAN(storage,nodisplay) {
    var typed = IMPPLAN_save_typed;
    IMPPLAN_save_typed = false;
    if (typeof storage === "undefined") return;
    // Until the stored list has loaded, the page's list may be empty or old, and
    // saving it would replace what is stored.
    if (IMPPLAN_loading) return;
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
        uniqueID      : $('#uniqueID').val()
    };
}

function send_IMPPLAN() {
    if (IMPPLAN_save_pending === null) return;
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
                   if (result == "Code 400") {
                       code_400(); //the user does not have write privileges!
                       return;
                   }
                   // Edits made since this save was sent are newer than its reply.
                   if (IMPPLAN_save_pending !== null || pending.edits !== IMPPLAN_edits) return;
                   // The table keeps one row per title and plan start (INSERT IGNORE), so a
                   // reply can be short a row the user still has, e.g. while a plan being
                   // typed briefly matches another item's. Keep the user's list; the next
                   // save stores the row again.
                   if (Array.isArray(result) && result.length >= pending.count) {
                       obj.IMPPLAN_items = result;
                   } else if (!pending.typed) {
                       // A save the user finished, not a pause in typing: the collision is
                       // real, and the extra item would be gone when the chart is reopened.
                       var msg = 'An Impression/Plan item has the same title and plan start as another, so only one of them is saved. Change its title or plan.';
                       window.alert(typeof xl === 'function' ? xl(msg) : msg);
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
                   var again = activeId ? document.getElementById(activeId) : null;
                   if (again) {
                       again.focus();
                       if (selStart !== null && typeof again.setSelectionRange === 'function') {
                           again.setSelectionRange(selStart, selEnd);
                       }
                   }
           }).always(function() {
                   IMPPLAN_save_active = false;
                   send_IMPPLAN();
           });
}

/*
 * Keeps the page's copy of a plan current while the user types, and saves it
 * once they pause, so a plan is not lost if the area is redrawn before it blurs.
 * Leaving the plan box saves it at once (its change handler).
 */
function plan_typed_IMPPLAN(item, text) {
    if (IMPPLAN_loading || !obj.IMPPLAN_items || !obj.IMPPLAN_items[item]) return;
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
 * Impression/Plan save goes out until that load lands (or ever, if it fails).
 */
function reload_IMPPLAN() {
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = null;
    IMPPLAN_save_pending = null;
    IMPPLAN_edits++;        // a reply still on its way is older than the reload
    IMPPLAN_load_gen++;     // so is a refresh sent before now
    IMPPLAN_loading = true;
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
        } else {
            obj.IMPPLAN_items = (localImpPlan !== null) ? localImpPlan : undefined;
        }
        return;
    }
    var current = (typeof gen === 'undefined') || gen === IMPPLAN_load_gen;
    if (current && localImpPlan === null) {
        // First load: take the stored list.
        build_IMPPLAN(obj.IMPPLAN_items);
        return;
    }
    // Keep the page's list; a refresh sent before a reload never replaces it.
    obj.IMPPLAN_items = (localImpPlan !== null) ? localImpPlan : undefined;
    if (localImpPlan !== null) build_IMPPLAN(obj.IMPPLAN_items, '1'); // coding lists only
}

/*
 * The page is going away (tab closed, form left) with a plan typed but not yet
 * sent: send the newest list. Not while a save is in flight: the beacon could
 * reach the server first and the older save would then replace it.
 */
window.addEventListener('pagehide', function() {
    var unsent = (IMPPLAN_typing_timer !== null) || (IMPPLAN_save_pending !== null);
    if (!unsent || IMPPLAN_save_active || IMPPLAN_loading || !obj || !Array.isArray(obj.IMPPLAN_items)) return;
    if (typeof navigator.sendBeacon !== 'function') return;
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = null;
    IMPPLAN_save_pending = null;
    navigator.sendBeacon(
        "../../forms/eye_mag/save.php?mode=update&store_IMPPLAN",
        new URLSearchParams(IMPPLAN_save_data(JSON.stringify(obj.IMPPLAN_items)))
    );
});
