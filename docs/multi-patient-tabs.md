# Multi-patient tabs (prototype) — running plan

Status: **prototype, in progress.** This is a working document kept with the
draft PR so design context is not lost between sessions. It will be trimmed or
moved under `docs/architecture/` before anything is merged.

Tracking issue: [#2556](https://github.com/openemr/openemr/issues/2556) —
"Improve OpenEMR sessions/cookie management".

## Goal

Let a user keep several patients open in **one** OpenEMR window and switch
between them without losing work, safely. Making the session cookie
`httponly` falls out of that once nothing needs JavaScript to rewrite it.

## Why the current mechanism is unsafe

Today a patient opened "in a new window" posts to `main_screen.php`, which
starts a second login session for that window (`$session->migrate(false)`).
All windows share one cookie jar, so each window keeps its own session ID in
JavaScript and `top.restoreSession()` writes it back into the cookie before
requests. Whichever window wrote the cookie last decides the session — and
therefore the `pid` — that a request acts on:

- **Race**: window A restores its cookie, window B's poll or autosave rewrites
  it before A's request leaves.
- **Forgotten call**: any request not preceded by `restoreSession()` (fetch,
  ajax, form post, iframe load, refresh, back button) goes out with whatever
  cookie is there. There are ~1,200 call sites to keep right by hand.
- **Silent**: the server cannot tell; a wrong-patient write just happens.

It also forces `cookie_httponly = false` for core
(`src/Common/Session/SessionConfigurationBuilder.php`).

## Decisions (Brady, 2026-12-12)

1. **One browser window, one visible patient.** No side-by-side windows of
   different patients — EMRs don't do this, for patient safety.
2. **Several open patients as in-app patient tabs.** Switching patients is one
   deliberate click; hidden patients' frames stay loaded so no work is lost.
3. **Max open patients is a global setting** (`gbl_pt_max_open`, default 4).
4. **Opening a patient always opens a patient tab** (or switches to the
   patient's tab when already open) — no "open in new tab/window" options.
   At the max, the user is told to close a patient first; nothing is closed
   for them. (Decided 2026-12-12, replacing the earlier plan to keep
   `gbl_pt_open_new_window` as a switch and to offer a pick-one-to-close
   dialog.) Removed: the Patient Finder checkbox, the Flow Board's "Open
   Patient in" setting, the patient bar's new-window menu, and the globals
   `gbl_pt_open_new_window` and `gbl_pt_list_new_window`. Max 1 is the
   one-patient-at-a-time setting.
5. Not a security fix; normal public PR flow.

## Design

### Server: patient tab registry in the session

One login session. The session holds the open patient tabs:

```
patient_tabs = {
  active: "<tabId>" | null,
  tabs: [ {id, pid, encounter, lastUsed}, ... ]   // at most gbl_pt_max_open
}
```

- **Open** (`pid`): reuse the tab if that patient is already open, otherwise
  add one; refuse with the open list when at the max.
- **Activate** (`tabId`): make it active and copy its `pid`/`encounter` into
  the session's main `pid`/`encounter` in the same write. Legacy code keeps
  reading the main `pid`/`encounter` unchanged.
- **Close** (`tabId`).
- **Legacy sync**: `PatientSessionUtil::setPid()` and
  `EncounterSessionUtil::setEncounter()` also update the active tab, so
  existing `set_pid` / `set_encounterid` flows keep working (opening a patient
  "in this tab" repoints the active patient tab, as today).
- Read-modify-write of the registry happens inside the reopened (locked)
  session, so two requests can't drop each other's change.

### Server: wrong-patient guard

Pages inside a patient tab tag their requests with that tab's ID
(`X-OpenEMR-Patient-Tab` header for ajax/fetch, `oe_patient_tab` field for
form posts). After the session is read, `interface/globals.php` rejects a
tagged request whose tab is not the active one (HTTP 409, "this page belongs
to another open patient — switch to that patient"). This covers a hidden
tab's autosave or poll, a save still in flight when the user switches, and a
second window that gets past the window lock.

Prototype limits: requests that are not tagged are let through (fail-closed
would break untagged legacy code); programmatic `form.submit()` does not fire
the submit event, so those posts are untagged. Later phases should move to
fail-closed for patient-scoped writes.

### Client: UI

```
[● SMITH, Phil ✎] [◆ BELFORD, Wanda] [▲ JONES, Ann] │ Calendar  Finder  Flow Board  Messages
▌● SMITH, Phil   DOB 1972-03-14 (54y M)   MRN 1001                 ← patient bar, Phil's colour
▌ Dashboard │ Encounter 2026-12-12 │ Visit History                 ← Phil's tabs only
```

- Tab row order: patient tabs, divider, the shown patient's chart tabs
  (Dashboard, Encounter, Visit History, ...), divider, then the tabs shared
  by all patients (Calendar, Messages, Finder, ...). Decided 2026-12-12.
- Each open patient gets a colour **and** a shape (not colour alone), shown on
  its patient tab, the patient bar, and an edge bar on the content area.
- Switching is click-only; the patient bar briefly highlights after a switch.
- The page must not jump when opening or switching patients: the patient bar
  shows a placeholder for the new patient until its dashboard loads, and is
  held at its height until it is complete (measured: content top stays put).
  Decided 2026-12-12.
- Similar-name warning when two open patients share a last name.
- Unsaved-work indicator on patient tabs; closing one with unsaved work asks
  first (reuses the #9538 prompt).
- At the max, a message says to close a patient to open another.
- Tab ownership: a tab opened while a patient is active belongs to that
  patient, except a known list of global tabs.

### Client: single-window lock

A second OpenEMR window of the same login (duplicate tab, pasted URL) is
detected with `BroadcastChannel`; it shows "OpenEMR is already open in another
window" with a "use this window" button that takes over and locks the other.

### Refresh and the main-screen token

Decided 2026-12-12. Reloading the main window closes every open patient's
pages (the patient tabs come back from the session, each on its dashboard),
so:

- The reload shortcuts (F5, Ctrl+F5, Ctrl+R / Cmd+R, Ctrl+Shift+R) are
  swallowed in every frame of the main window (`library/js/reload-guard.js`,
  autoloaded).
- The browser's leave-page prompt is always on (`main.php`). Browsers show
  their own generic text there; the reload button and menu cannot be blocked.
- `main.php` accepts its `token_main` on every load (it still has to match the
  session, so the screen is only reachable through login). The old one-time
  use (`prevent_browser_refresh` = 2, the default) turned a confirmed refresh
  or a duplicated tab into a logout of the whole session; the window lock now
  handles a second window.
- `prevent_browser_refresh` is retired (upgrade deletes its stored value,
  with `gbl_pt_open_new_window` / `gbl_pt_list_new_window`).

### Removing cookie swapping

With one window per login there is one session, so `restoreSession()` becomes
a no-op (`restore_sessions` = 0) and the core cookie can be `httponly`. Side
effect: logging in from a second browser tab now replaces the first window's
session (the login page can no longer expire the old cookie from JavaScript;
`main_screen.php` already migrates to a fresh session ID on login).

## Phases / status

- [x] Running plan doc (this file)
- [x] Server registry (`src/Tabs/PatientTabs/`) + session sync from
      `setPid()`/`setEncounter()` + `gbl_pt_max_open` global
- [x] Patient tabs endpoint `library/ajax/patient_tabs.php`
      (open / activate / close / list / claim_window)
- [x] Wrong-patient guard (`PatientTabGuard`, run from `interface/globals.php`)
      + client tagging (`library/js/patient-tab-tagging.js`, autoloaded)
- [x] Tabs UI (`interface/main/tabs/js/patient_tabs.js`): patient tabs left of
      the tab row, per-patient chart tabs parked/unparked, colour + shape
      markers, edge bar, switch highlight, unsaved indicator, similar-name
      warning, limit dialog
- [x] Every way of opening a patient goes through `openPatientTab()`: Patient
      Finder row click, Flow Board, duplicate patients page, and any page that
      sets `RTop.location` to a dashboard (`set_pid`) link (calendar, reports,
      messages, ...). Open-in options and their globals removed.
- [x] Server fallback: a page that sets the pid itself (not through
      `openPatientTab()`) also gets a new tab when under the max
- [x] Single-window lock (`interface/main/tabs/js/window_lock.js`) + server
      window check
- [x] `restore_sessions` = 0, core cookie `httponly`
- [x] Isolated tests for `PatientTabSet` and `PatientTabGuard`
- [ ] E2E test (switch without losing work; parked-tab request refused)
- [x] Window lock exercised in a browser (2026-12-12)
- [x] Refresh: reload shortcuts swallowed, leave-page prompt always on,
      main-screen token reusable, `prevent_browser_refresh` retired
- [x] Upgrade: drop stored `gbl_pt_open_new_window` / `gbl_pt_list_new_window`
      / `prevent_browser_refresh` values
- [ ] Flow Board `setting_new_tab` / `setting_new_window` user settings
      are now unused, and `library/js/flowBoard.js` still has the (now inert)
      Settings box code and its jest tests
- [ ] Move CSS into theme SCSS; move limit dialog markup into Twig

### Verified by hand (Selenium, 2026-12-12)

- Opening Phil then Wanda: two patient tabs; Phil's `pat`/`enc` tabs parked
  as `pat~<id>`/`enc~<id>`, Wanda's shown; session pid = 3.
- Phil's tab showed the unsaved marker (his dashboard frame had
  `somethingChanged`).
- A request from Phil's parked frame → 409 `patient_tab_inactive`; the same
  request from Wanda's frame → 200.
- Switching back to Phil: his frame kept its in-page state; session pid = 1.
- Session cookie not visible to `document.cookie` (httponly).
- With `gbl_pt_max_open` = 2: an `RTop.location` dashboard link opened Phil
  in a patient tab; a Patient Finder row click opened Wanda in a second; a
  third patient was refused with "You already have the most patients open
  that you can (2). Close a patient to open another." and nothing changed.

- Window lock (checked while `prevent_browser_refresh` still existed, set to 1
  so a second `main.php` load was allowed): a second window of the same login locked with "OpenEMR is
  already open in another window"; "Use OpenEMR in this window" made it the
  window in use and locked the first ("now in use in another window").
  The lock texts showed empty at first because `xl()` returns '' until
  i18next has loaded; they now fall back to English and are re-filled once
  translations load.

## Prototype design notes


- **Chart tabs are an explicit list** (`pat`, `enc`, `ens`, `rev`, `pop`, and
  Flow Board `flb_pat_*`); every other tab is shared. The plan's "patient-owned
  by default" rule needs every tab and menu target classified first.
- **Parking renames tabs** (`name~<patientTabId>`) instead of removing them,
  because `navigateTab()`/`tabCloseByName()` find tabs by name and removing a
  tab from the Knockout list destroys its iframe (and the user's work).
- **Pages that set the pid themselves** (not via `RTop` or
  `openPatientTab()`, e.g. the billing report, Messages document attach) are
  followed by the server: an open patient's tab becomes active, otherwise a
  new tab opens when under the max; at the max the active tab is repointed
  (the pid is already set, so the server can't refuse). The client follows
  (`followPatientChange()`).
- **Untagged requests pass the guard.** Dialog iframes (`dlgopen`) sit in the
  main window, not in a tab, so they are untagged; so are popups.
- **`clearPatient()` / `unset_pid` race**: a page that clears the patient and
  immediately opens another (billing report) can have the clear land after
  the open. Pre-existing for the session pid; with patient tabs it can also
  close the newly opened tab.
- **Second login** from another browser tab now replaces the first window's
  session (the login page can no longer expire the httponly cookie from JS).
- `main_screen.php` still accepts the old new-window post (`patientID`);
  nothing in core sends it any more.

## Next phase (after the tabs prototype): saving from hidden patient tabs

Brady, 2026-12-12: hammer out the tabs prototype first, then work out how to
let work in a hidden (parked) patient tab save safely — e.g. an autosave that
fires after the user switched patients. Today the guard refuses those
requests (409), so nothing is lost or mis-filed, but the save does not happen.

Candidate approach: instead of refusing a request that names a non-active
patient tab, the guard gives that one request the tab's own pid and
encounter (in memory only; the core session is read-only by default, so the
session's main patient is unchanged). The request then acts on the patient
whose page sent it. Needs: no session writes during such a request (or a
refusal if it tries, e.g. a `setPid()`), audit logging of the tab's
patient, and a decision on whether reads are allowed the same way.

## Open questions

- Which existing tabs are global vs patient-owned (needs a full list of menu
  entries and `navigateTab` callers).
- Whether `gbl_pt_open_new_window` = off should simply mean max 1.
- Fail-closed for untagged patient-scoped writes: how to get coverage first
  (CSRF token bound to the tab is one option).
- Coordinate with David Eschelbacher, author of the current patient bar /
  new-window UI.
