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
function store_IMPPLAN(storage,nodisplay) {
    if (typeof storage === "undefined") return;
    // One save at a time, oldest first: the server replaces the whole list on
    // each save, so two in flight can land out of order. A newer snapshot
    // replaces a queued one; a redraw asked for by either is kept.
    var wantsDisplay = (typeof nodisplay === "undefined") ||
        (IMPPLAN_save_pending !== null && IMPPLAN_save_pending.display);
    IMPPLAN_edits++;
    IMPPLAN_save_pending = {parameter: JSON.stringify(storage), display: wantsDisplay, edits: IMPPLAN_edits};
    if (IMPPLAN_save_active) return;
    send_IMPPLAN();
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
           data         : {
             parameter     : pending.parameter,
             action        : 'store_IMPPLAN',
             pid           : $('#pid').val(),
             form_id       : $('#form_id').val(),
             encounter     : $('#encounter').val(),
             uniqueID      : $('#uniqueID').val()
           }
           }).done(function(result) {
                   if (result == "Code 400") {
                       code_400(); //the user does not have write privileges!
                       return;
                   }
                   // Edits made since this save was sent are newer than its reply.
                   if (IMPPLAN_save_pending !== null || pending.edits !== IMPPLAN_edits) return;
                   obj.IMPPLAN_items = result;
                   if (!pending.display) {
                       build_IMPPLAN(obj.IMPPLAN_items, '1');
                       return;
                   }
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
 */
function plan_typed_IMPPLAN(item, text) {
    if (!obj.IMPPLAN_items || !obj.IMPPLAN_items[item]) return;
    obj.IMPPLAN_items[item].plan = text;
    IMPPLAN_edits++;
    clearTimeout(IMPPLAN_typing_timer);
    IMPPLAN_typing_timer = setTimeout(function() {
        store_IMPPLAN(obj.IMPPLAN_items, '1');
    }, 1500);
}
