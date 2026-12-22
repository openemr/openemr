# Multi-patient tabs (prototype) — running plan

Status: **prototype, in progress** (last updated 2026-12-17). Since 2026-12-17 the work
continues in [#16453](https://github.com/openemr/openemr/pull/16453) (David Eschelbacher,
from his fork) while Brady is on leave; #16162 holds the history up to then. This is a working document kept with the
draft PR so design context is not lost between sessions. It will be trimmed or
moved under `docs/architecture/` before anything is merged.

Tracking issue: [#2556](https://github.com/openemr/openemr/issues/2556) —
"Improve OpenEMR sessions/cookie management".

## Where to resume (roadmap, updated 2026-12-17)

- [x] **Badge row and the Calendar badge** (David, 2026-12-17). The open
      patients moved from their row above the tab row to a badge row at the
      very top of the page, above the menu, shown as pill badges instead of
      tabs. The first badge, Calendar, shows no patient (see "Calendar badge:
      no patient shown" under Client: UI).
- [x] **Home badges: Calendar, Finder, Flow Board** (David, 2026-12-17). All
      three are badges at the start of the badge row, with a divider before
      the patients, and are gone from every menu (standard, Custom, front
      office, answering service, chart review). While one is shown there is
      no patient, no patient bar and no tab row; none of the three ever has a
      tab in the tab row (see "Home badges" under Client: UI).
- [x] **Home badges: Recalls, Messages, Tasks** (David, 2026-12-20). The
      other pages about no one patient join them, and leave the menus the
      same way. A link from a patient's chart that opens one (the Tasks
      card's "Open in Tasks" and "New task") now shows no patient too; the
      page still filters to that patient from its link.
- [x] **Multiple Patient Tabs switch and Worklists** (David, 2026-12-20).
      - `gbl_multi_patient_tabs`, "Multiple Patient Tabs", in the new UI/UX
        Enhancements section of Globals, off by default like every switch
        there. Off: one patient at a time. Opening another patient replaces
        the one shown (`PatientTabSet::openAlone()`, asking first about unsaved
        changes), with no badge row and no limit dialog; Calendar, Finder,
        Flow Board, Recalls, Messages and Tasks are menu items with tabs in the
        tab row again (`"global_req_strict": ["!gbl_multi_patient_tabs"]`). The
        new safety checks stay: a replaced patient's pages name a tab that is
        gone, so the guard refuses their saves. It is not today's master: the
        globals Brady retired (open in new window, prevent browser refresh)
        stay retired.
      - On: Calendar and Finder are fixed badges (no x). Flow Board, Recalls,
        Messages and Tasks are worklists: a new Worklists menu opens them, and
        opening one any way adds its badge, which stays, remembered per user
        across logins (user setting `patient_tabs_worklists`), until its x
        removes it and closes its page. Flow Board is on the row by default
        (2026-12-20): not every role uses it, but a clinic that runs on it must
        not find it gone; a user's first change of worklists replaces the
        default (`HomeView::defaultWorklists()`).

The tabs prototype is done and reviewed (out of draft; CI green; CodeRabbit
rounds addressed). The agreed next work is the plan in "Plan: no
wrong-patient writes" below, in this order. Brady, 2026-12-13: "concrete
plan … lets start plugging away."

- [x] Session pid/encounter fixes (plan 5, items 1-3): `setEncounter()`
      written together and checked, direct session writes routed through
      `setPid()`/`setEncounter()`, misc billing claim in the form's address.
- [ ] **Step 1: page stamps** (plan 1). In progress:
  - [x] Slice A (2026-12-13): `PatientPageStamp` (shown tab + pid, HMAC
        with the session's CSRF key under its own subject) as a meta tag
        from `Header::setupHeader()`; `request-tagging.js` sends it
        (`X-OpenEMR-Patient-Page` header, `oe_patient_page` field), popups
        included; `PatientTabGuard` requires every tab a request names (tag
        and stamp) to be the shown one. A patient frame's request with a
        stamp for another tab, or a stamp not signed for this session, is
        refused (409; the refusal names the frame's own tab, where the
        page is, since 2026-12-14); a request that
        names no tab (shared tabs, popups) with such a stamp is only logged
        ("not refused yet"), to find the pages that belong to no patient.
        Tests: `PatientPageStampTest`, `PatientTabGuardTest`, Jest
        request-tagging, E2E
        `testAPageBuiltForAnotherPatientIsCoveredInThisPatientsFrame`.
        Closes gaps 2 and 3 for patient frames.
  - [x] Slice B (2026-12-14): page loads in a hidden patient's frame,
        by the Navigation API rather than the planned query parameters
        (Brady's pick, 2026-12-14). Why: once a misplaced page is covered
        and `inert` (slice C), a shown frame's link click or GET form names
        the active tab and passes anyway, and a hidden frame cannot be
        clicked. Its page loads come from script (timers,
        `location.href =`, `reload()`), which a click handler never sees,
        and parameters in URLs would be copied by legacy code
        (`REQUEST_URI` in return links, `location.href` handed to
        `navigateTab()`/`dlgopen()`, forms with no action) into other
        frames and refuse good page loads. How: `request-tagging.js`
        listens for the frame's `navigate` event and asks the main window
        (`holdPatientTabNavigation()`); when the frame's patient tab is
        hidden, the navigation is cancelled and held, the latest one per
        frame, and `replayHeldNavigations()` makes it (assign, replace or
        reload) when the tab is unparked, after the server has switched.
        Held, not refused: a page that moves on after a save that finished
        after the switch, or refreshes itself, then does so for its own
        patient, and a link that changes data acts for that patient. Left
        alone: form posts (the server refuses them, with the "Not saved"
        page), moves within the page, other sites, back/forward, events
        the page may not cancel, and browsers without the API. A held
        navigation is dropped if its frame closed or went to another page.
        What is left for page loads on the server is step 3's database
        write check. Tests: Jest request-tagging ("going to another page")
        and patient-tabs ("a hidden patient's page going to another
        page"), E2E `testAHiddenPatientsPageWaitsToChangePagesUntilItsPatientIsShown`.
        The cover's E2E test now switches only the server to get a page
        built for another patient, since the browser holds the page load
        it used before.
  - [ ] Slice C, in two parts:
    - [x] The mismatch cover (2026-12-14, brought forward from CodeRabbit's
          review of slice A: the 409 alone marked the wrong tab and showed
          nothing in the frame). Each page tells the main window, once
          loaded, which tab its stamp names (`request-tagging.js`,
          `reportPage()`); `checkPatientPage()` in `patient-tabs.js`
          compares it with the frame's tab (`patientTabIdForWindow()`, so
          nested frames and dialogs too) and covers a mismatched page: a
          dimmed overlay, everything under it `inert`, "This page was
          opened for another patient … Reload". The check waits for the
          page's other load handlers and then for the patient-tabs queue
          (`oneAtATime`), because a link to another patient builds that
          patient's page in this frame and its own load handler
          (`left_nav.setPatient()`) switches tabs and parks this one; so no
          cover flashes over a page that is about to be parked. Skipped:
          frames of no patient tab, the refusal pages
          (`data-patient-tab-refusal`), a frame that moved on to another
          document meanwhile. The guard's stamp refusal now names the
          frame's tab. Tests: Jest `patient-tabs.test.js` ("a page built
          for another patient than its frame's") and request-tagging ("a
          loaded page"), E2E (covered, refused, Reload rebuilds it for the
          shown patient).
    - [x] CodeRabbit on the cover (2026-12-14): the Reload button takes
          the focus when the covered page is in view, at once or when its
          frame comes into view (`showPatientTab()`, `activateTab()`), never
          while it is out of view.
    - [ ] Tab ownership from the stamp (drop `PATIENT_CHART_TAB_NAMES`).
  - [ ] Slice D: the shared-page list from the log of slice A, then refuse
        (not just log) stamped requests that name no tab.
  - [ ] With it: `PatientContext` per request (plan 5.5) and the
        single-writer refactor (plan 5.4).
  - Decision: the stamp names the tab and pid, not the encounter. Picking
    another encounter of the same patient is not a patient mix-up; whether
    the encounter matches is step 2's check.
- [ ] Step 2: consistency checks (plan 2): encounter belongs to patient,
      request pid matches the stamp.
- [ ] Step 3: database write check, log-only (plan 3).
- [ ] Step 4: hidden-tab autosave for the first marked endpoints (plan 4).
- [ ] Patient tab list into the database, drift check, health-check
      warning (plan 6, "No reliance on the session lock"); then remove what
      was only there for the session lock (listed in plan 6).
- [ ] Step 5: database write check enforced, once the log is empty.
- Also in this PR if needed: dual monitors, the shared modal. Later PR: the
  endpoint as a front-controller route.
- Master merged 2026-12-14 (4b9fded742): CI had stopped running because the
  branch conflicted with the patient flags work (#15913). Kept: the flag
  badges and the Patient Flags card; `clearPatient()` takes master's
  `clearSession` argument. Left out on purpose: master's "open the patient
  in a new window or tab" menu in the patient bar (`openPatientElsewhere()`
  etc.), which this branch retired. The flags card's own "patient changed"
  refusal (`DashboardHeaderSync`) stays as master has it; on this branch the
  guard refuses a hidden patient's flag change first. If CI stops running
  again, check for a merge conflict first. Both sides had taken
  `v_database` 596 and git merged that silently; the Database Version Check
  caught it, and the branch is now on 597 (c46e3177f3). Check the number
  again right before merge.
- CodeRabbit on the merge (2026-12-14), fixed: claiming the window no
  longer takes `patients/demo` (`PatientTabsEndpoint::needsPatientAccess()`;
  a login without it had its whole main screen locked), and the claim's
  answer names no patients (`{"claimed": true}`). `clearPatient()`'s
  fallback `unset_pid` (no patient tab shown) now waits its turn in
  `oneAtATime()`, so a patient opened just after is not cleared by it.
- CodeRabbit on slice B (2026-12-14), fixed in 0e035c5835:
  - **Form saves were stopping** (outside-diff finding, confirmed by an E2E
    test and the PHP log: "SQL Escaping ERROR … oe_window"). Pages that
    save their whole post, one column per field (`formSubmit()`:
    Dictation, GAD-7, PHQ-9, SDOH, Note, Review of Systems, Bronchitis,
    Ankle Injury, eye_mag), tried to save the routing fields
    `request-tagging.js` adds to form posts, and died. This dates from the
    request tagging itself, not slice B. `interface/globals.php` now takes
    `PatientTabGuard::ROUTING_FIELDS` out of the request and the
    superglobals once the guard has run (`HttpRestRequest::removeFields()`,
    one of the classes the superglobal rule lets bridge them). E2E
    `testAFormThatSavesEveryPostedFieldStillSaves` (Dictation; GAD-7's
    table only exists once that form is installed).
  - A held page load whose frame then went to another site made
    `replayHeldNavigations()` throw partway through a patient switch; it
    now drops such an entry and goes on.
- Master merged again 2026-12-14 (184d0db761), no conflicts; master's FHIR
  Task work (#16205) took `v_database` 597, so the branch is on 598.
- CodeRabbit on 72e4083a70 (2026-12-14), all six fixed:
  - **The Billing Manager's insurance link closed the patient shown**
    (`toInsurance()` in `interface/billing/billing_report.php` still called
    `clearPatient(false)`, which now closes the patient's tab and its pages
    without asking about unsaved work). It now opens the claim's patient
    with `openPatientTab()` (their own tab, or theirs shown), stops if the
    limit dialog came up instead, and only then loads the insurance page.
    E2E `testTheBillingManagersInsuranceLinkOpensItsPatientWithoutClosingTheOneShown`
    (fails on the old code). The edit keeps the file's line count, so the
    inline-HTML baseline for that file is unchanged.
  - **A late report from a hidden patient while the server switched to a
    third patient** (`followPatientChangeNow()`): the third patient was
    shown with the previous patient's bar, and the hidden page's held
    encounter pages were opened in the third patient's chart. Now the third
    patient is shown as their own tab knows them and the call resolves
    false, so the held pages stay unopened. Jest test.
  - The guard let a window not in use through on the claim header alone;
    now only the claim itself (`mode=patient_tabs`, `action=claim_window`)
    gets through (`PatientTabGuard::isWindowClaim()`; guard test cases for
    the header on another request and on a page).
  - Follow-up on bde2526a9d: the insurance page replaced the new patient's
    dashboard before it set the patient, so the tab kept its placeholder and
    switching away and back reloaded the dashboard over the insurance page
    (reproduced by the E2E test). `toInsurance()` sets the patient itself
    (`left_nav.setPatient()`, as it did before), then loads the page; the E2E
    test now switches away and back. The claim exemption also requires the
    claim's page (`library/ajax/set_pt.php`, by script name); E2E
    `testOnlyTheWindowClaimItselfGetsThroughFromAnotherWindow` sends the whole
    claim to another page (409) and to `set_pt.php` (200).
  - Tests: the held-navigation Jest test now really switches to the third
    patient (max 3) before checking nothing replayed; the limit E2E test
    waits until the frame has stepped back off the limit page; E2E teardown
    quits the browser even if the settling wait throws.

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
  `EncounterSessionUtil::setEncounter()` also update the registry, so
  existing `set_pid` / `set_encounterid` flows keep working. A new pid makes
  that patient's tab active, or opens a new tab for it; at the max the change
  is refused (limit modal) and nothing changes. A tab is never repointed to
  another patient. A new encounter goes to the active tab, in the same
  session write as the session's encounter, and only while the session's
  patient is still the request's (`PatientTabService::setMainEncounter()`);
  another patient's encounter is refused too.
- Read-modify-write of the registry happens inside the reopened session.
  With a session handler that locks, two requests can't drop each other's
  change; without one they can. Correctness must not rest on this: see "No
  reliance on the session lock" (the registry moves to the database).

### Server: wrong-patient guard

Pages inside a patient tab tag their requests with that tab's ID
(`X-OpenEMR-Patient-Tab` header for ajax/fetch, `oe_patient_tab` field for
form posts). After the session is read, `interface/globals.php` rejects a
tagged request whose tab is not the active one (HTTP 409). This covers a
hidden tab's autosave or poll, a save still in flight when the user switches,
a dialog left open across a switch (dialogs carry the patient tab of the page
that opened them), and a second window that gets past the window lock. The
refusal names the tab (`X-OpenEMR-Patient-Tab-Refused`) so the patient tab
shows a "not saved" icon; a refused form post gets a "Not saved" page with Go
Back.

Page stamps (step 1, slice A): each page built while a patient is shown
also carries a signed stamp of that patient tab (`PatientPageStamp`, a meta
tag from `Header::setupHeader()`), sent back as `X-OpenEMR-Patient-Page` /
`oe_patient_page`. Every tab a request names, tag and stamp, must be the
shown one, so a page built for another patient is refused even in a frame
whose tag is active. A stamped request that names no tab is only logged for
now. In the browser, such a page is covered as soon as it loads (slice C,
`checkPatientPage()`), so the 409 is only the backstop. Both apply only to
pages that belong to a patient tab (its chart frames and the dialogs they
open): a standalone popup or a shared tab names no patient tab, so it is
not covered, and its request with another patient's stamp is only logged
until slice D refuses it.

Prototype limits: requests that are not tagged are let through (fail-closed
would break untagged legacy code); programmatic `form.submit()` does not fire
the submit event, so those posts are untagged. Later phases should move to
fail-closed for patient-scoped writes.

Note (Brady, 2026-12-13): OpenEMR does many GETs that change data (delete
links, `set_pid`, mode parameters), so a check that only covers POSTs, or
that lets page loads through because they "only read", is not enough. Plain
page loads (links, `location.href`, an iframe's `src`), `window.open`
popups and `sendBeacon` carry no tag today. See "Plan: no wrong-patient
writes" below. Since slice B (2026-12-14), a page load in a hidden
patient's frame waits until that patient is shown (Navigation API).

### Client: UI

```
(Calendar) (Finder) (Flow Board) (Messages ×) (Tasks ×) │ (● Belford, Phil ×) (◆ Moore, Wanda ✎ ×)   ← badge row (worklists added by this user)
  Worklists  Patient  Fees  Modules  ...                          ← the menu (Worklists: Flow Board, Recalls, Messages, Tasks)
▌[photo] ● Phil Belford  ×   PID 1 • Male • DOB 1972-02-09        ← patient bar: shape + name in Phil's colour (hidden on a home view)
▲ Dashboard │ Visit History ┆ Reports                             ← Phil's chart tabs, then shared tabs (hidden on a home view)
▌ (content, edge in Phil's colour)
```

- Badge row (2026-12-17, replacing the patient row of 2026-12-13): a row at
  the very top of the page, above the menu (`#patientBadges_div` in
  `main.php`, template `patient-badges`). The home badges first, a vertical
  divider when a patient is open, then one pill badge per open patient in
  the order opened. A badge not shown is outlined in its patient's colour
  with grey text; the shown one is filled and bold. Always there (the menu
  no longer has the home views), one height, so nothing below it moves.
- Home badges (2026-12-17; Recalls, Messages and Tasks 2026-12-20, as
  worklists the user adds and removes): Calendar,
  Finder, Flow Board, Recalls, Messages and Tasks, each shown only
  to a user who may open it (`OpenEMR\Tabs\HomeView`: the menu's ACL and
  global checks, `data-home-badges` on the script tag). Hidden in every
  menu file while Multiple Patient Tabs is on; Flow Board, Recalls, Messages
  and Tasks are in the Worklists menu instead, and their badges have an x. Clicking one shows no patient, as the Calendar badge below
  does, then its page (its tab, opened if it isn't, kept as it is if it
  is). While one is shown the patient bar and tab row are hidden
  (`d-none`), so the page takes their space. They never appear in the
  tab row (`sharedTabs` leaves them out). If something else shows one of
  their tabs while a patient is shown (a keyboard shortcut, the Finder
  after a patient closes, the message and task counters, the Tasks card's
  links), no patient is shown, as with a badge.
- Calendar badge: no patient shown (2026-12-17). Clicking it parks the shown
  patient's chart tabs as a switch does (unsaved work is kept), clears the
  patient bar and the window title's patient, and shows the Calendar tab
  (opened if it isn't). The server's `show_none` action (`PatientTabSet::showNone()`)
  leaves every patient open with none active and sets the session's pid and
  encounter to 0, so the guard refuses every patient tab's requests (each
  names a tab that isn't the active one) until the user picks a patient
  again. A page of an open patient that reports while none is shown (a late
  load) stays on its own badge; a link to an open patient switches to them
  and brings back their parked chart.
- Tab row order: the shown patient's chart tabs (Dashboard, Encounter, Visit
  History, ...), divider, then the tabs shared by all patients (Reports,
  admin pages, ...). Decided 2026-12-12; the home views left the tab row
  2026-12-17.
- Each open patient gets a colour **and** a shape (not colour alone), shown on
  its badge, the name in the patient bar, and an edge bar on the patient
  bar and content area. No reds or greens.
- Switching is click-only; the patient bar briefly highlights after a switch.
- The page must not jump when opening or switching patients: the patient bar
  shows a placeholder for the new patient until its dashboard loads, and is
  held at its height until it is complete (measured: content top stays put).
  Decided 2026-12-12.
- Look-alike icon on patient tabs (same or sound-alike last name, same birth
  date, same initials and birth year). Passive, no popup.
- Unsaved-work indicator on patient tabs; closing one with unsaved work asks
  first (reuses the #9538 prompt, the browser's `confirm()` for now).
- "Not saved" icon on a patient tab whose save was refused while hidden.
- At the max, the limit modal (the one modal): lists the open patients, each
  with a Close button.
- Tab ownership (today): decided in the browser by tab name. A tab named in
  `PATIENT_CHART_TAB_NAMES` (`pat`, `enc`, `ens`, `rev`, `pop`) or starting
  with `flb_pat_` belongs to the patient shown when it opened; every other
  tab is shared. The server does not flag pages. The plan below replaces
  this with server-flagged pages (owned by default, a short list of shared
  pages).

### Client: single-window lock

A second OpenEMR window of the same login (duplicate tab, pasted URL) is
detected with `BroadcastChannel`; it shows "OpenEMR is already open in another
window" with a "use this window" button that takes over and locks the other.

### Refresh and the main-screen token

Decided 2026-12-12. Reloading the main window closes every open patient's
pages (the patient tabs come back from the session, each on its dashboard),
so:

- The reload shortcuts (F5, Ctrl+F5, Ctrl+R / Cmd+R, Ctrl+Shift+R) are
  swallowed in every frame of the main window (`public/js/patient-tabs/reload-guard.js`,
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
- [x] Patient tabs endpoint: `library/ajax/set_pt.php`, mode `patient_tabs`
      (`PatientTabsEndpoint`; at first a new `library/ajax/patient_tabs.php`,
      which the frozen-legacy-directory check refuses)
      (open / activate / close / list / claim_window)
- [x] Wrong-patient guard (`PatientTabGuard`, run from `interface/globals.php`)
      + client tagging (`public/js/patient-tabs/request-tagging.js`, autoloaded)
- [x] Tabs UI (`public/js/patient-tabs/patient-tabs.js`): patient tabs on
      their own row above the tab row, per-patient chart tabs
      parked/unparked, colour + shape markers, edge bar, switch highlight,
      unsaved indicator, look-alike icon, not-saved icon, limit dialog
- [x] Every way of opening a patient goes through `openPatientTab()`: Patient
      Finder row click, Flow Board, duplicate patients page, and any page that
      sets `RTop.location` to a dashboard (`set_pid`) link (calendar, reports,
      messages, ...). Open-in options and their globals removed.
- [x] Server fallback: a page that sets the pid itself (not through
      `openPatientTab()`) also gets a new tab when under the max
- [x] Single-window lock (`public/js/patient-tabs/window-lock.js`) + server
      window check
- [x] `restore_sessions` = 0, core cookie `httponly`
- [x] Isolated tests for `PatientTabSet` and `PatientTabGuard`
- [x] E2E test `tests/Tests/E2e/PatientTabsTest.php` (switch keeps the first
      patient's page; hidden patient's request refused and marked not saved;
      one over the max shows the limit dialog and changes nothing). The E2E
      helper `XpathsConstants::ACTIVE_TAB` now looks in the tab row only (it
      was taking the shown patient tab or the chart/shared divider).
      Full E2E suite on the branch before that fix: 10 failures and 1 error,
      all in the main-menu-link and therapy group classes; after it those
      classes pass (Hh 92, Ii + Jj + TherapyGroupCsrf 29).
- [x] Window lock exercised in a browser (2026-12-12)
- [x] At-the-max fix: `setPid()` refuses instead of repointing; limit dialog
      (lists open patients with Close buttons) for every way of hitting the
      max; new patient checked before saving
- [x] Dialogs (`dlgopen`) carry the patient tab of the page that opened them
- [x] Palette without reds and greens; the shown patient's shape and colour on
      the name in the patient bar; look-alike check widened (same or
      sound-alike last name, same birth date, same initials and birth year)
- [x] A refused save from a hidden patient tab shows: the patient tab gets a
      red "not saved" icon until the user switches back, and a refused form
      post leaves a "Not saved" page with Go Back in its frame
- [x] Screen space: open patients on their own row above the tab row;
      patients not shown in plain grey, the shown one bold and filled
- [x] Refresh: reload shortcuts swallowed, leave-page prompt always on,
      main-screen token reusable, `prevent_browser_refresh` retired
- [x] Upgrade: drop stored `gbl_pt_open_new_window` / `gbl_pt_list_new_window`
      / `prevent_browser_refresh` values, and the Flow Board's open-patient
      user settings
- [x] Flow Board: the inert Settings box code removed (`flowBoard.js`, its
      config, styles and jest tests); upgrade deletes the stored
      `setting_new_tab` / `setting_new_window` user settings
- [x] CSS moved into the themes (`interface/themes/core/patient_tabs.scss`,
      imported by `core.scss` so every theme has it); dark themes
      (`style_dark`, `style_solar`) set `$patient-tab-dark-theme: true` and get
      a lighter palette with dark text on the shown patient's tab. The limit
      dialog's markup and text are `<template>`s in `tabs_template.html.twig`
- [x] Merge conflict with master (2026-12-13): `sql/8_6_0-to-8_7_0_upgrade.sql`.
      Master's #16101 appended `jwt_grant_history` blocks where this branch
      appended its cleanup blocks; kept both, master's first (merge
      98e9f7e5aa; `#If`/`#EndIf` balanced, 15 each).
- [x] JS placement (`CONTRIBUTING.md`, from #15724), done 2026-12-13. The
      files this branch added moved to `public/js/patient-tabs/`; existing
      files it edits stay where they are (Brady: the diff matters more):
      - `look-alike.js` (module): the look-alike check and Soundex.
        `patient-tabs.js` loads it with a dynamic `import()`.
      - `reload-guard.js` (module, autoloaded as `type: module`).
      - `window-lock.js` (module): the window handshake is
        `createWindowLock()`; the lock screen's markup and text are a
        `<template>` in `tabs_template.html.twig`, translated by Twig, which
        also ends the "texts blank before i18next loads" workaround.
      - `refusal-page.js` (module): the limit and not-saved pages, which now
        have no inline script; their data is in `data-` attributes.
      - `request-tagging.js` and `patient-tabs.js` stay classic scripts loaded
        with `<script src>`, on purpose: tagging must wrap XHR, fetch and form
        posts before any page script runs, and `patient-tabs.js` must add to
        `app_view_model` before `main.php` applies the Knockout bindings in an
        inline script at the end of its body. Modules run after the page is
        parsed, too late for both. Neither has imports or exports.
      - Request tagging now resolves URLs against `document.baseURI` and
        compares with `window.origin`, as the browser does for requests (a
        frame can be `about:blank` with its parent's origin).
      Jest tests in `tests/js/patient-tabs-*.test.*`: look-alike (24),
      reload guard (11), request tagging (9, loaded into a frame of the test
      page as in the main window), window lock (6), refusal pages (9).
      The earlier Selenium checks (look-alike, dialogs, not saved, limit at
      max 2, reload keys, window lock) and the E2E test pass on the moved
      code. Edits to inline script that already existed (`main.php`'s
      leave-page prompt, `new_comprehensive.php`'s Create check) stay as
      small edits to legacy code.
- [x] Compact tab layout checked (2026-12-13). The row's fixed 47px height
      (measured from the full layout) stretched the patient tabs taller than
      the compact chart tabs. Now there is no fixed height: with no patient
      open the row holds a placeholder shaped like a tab, the patient tabs'
      top edge matches the tab styles' 4px, and the shown patient tab has a
      bottom border like the others, so the row is one tab high in either
      layout: measured 48px full and 33px compact with none, one and three
      patients open.
- [x] Memory check (2026-12-13, Selenium's Chrome, max set to 8): each
      patient opened with its dashboard, and an encounter where it had one.
      Per patient about +1.9 MB of JavaScript heap, +4,000 page elements and
      +3 frames, growing evenly (6.0 MB / 5,653 elements with none open,
      13.5 MB / 21,857 with 4, 17.7 MB / 29,672 with 6). Closing all six
      gave it back (7.8 MB / 6,273 elements, no chart tabs left), so closed
      patients' pages are released. Not measured: the browser's whole
      memory (layout, images), and a low-end clinic PC; still worth a look
      there before recommending a max above 4. Script: worktree
      `tmp/memory.php`.
- [ ] F5 blocked in a real browser (WebDriver ignores reload keys)
- [x] New screenshots for the PR (2026-12-13): status comment
      (issuecomment-7678881376) with the patient row, bar name, look-alike
      pair, not-saved icon and page, keyboard focus, limit dialog, window
      lock, dark and compact; images on the fork branch
      `pr-16162-screenshots` under `pr-16162/status/`. Script: worktree
      `tmp/status.php`.
- [ ] Likely this PR, if needed (was planned as a separate PR): one shared OpenEMR modal for the unsaved-work
      prompt and the last `alert()`. The browser's `confirm()` is used in
      three places: closing a patient tab (`patient-tabs.js`), and closing an
      ordinary tab (`tabs_view_model.js`, two places). Replacing only the
      patient-tab one would make them differ, so all three move together.
      Same for `alert('Could not open the patient.')` in `openPatientTab()`.

### Testing (2026-12-13)

Run with `openemr-cmd worktree exec feat-multi-patient-tabs <cmd>`.

- **PHP, isolated** (`pit`, no database), `tests/Tests/Isolated/Tabs/PatientTabs/`:
  `PatientTabSetTest` (the registry), `PatientTabGuardTest` (which requests
  are refused, the refused-tab header, the not-saved page),
  `PatientTabServiceTest` (session's pid/encounter follow the active tab,
  nothing changes at the max, window claim), `PatientTabsEndpointTest`
  (every action and error answer; the patient lookup is injected, so no
  database), `PatientTabLimitResponseTest` (page for a frame load, JSON for
  a script); plus `MainScreenTokenTest`.
- **JavaScript, Jest** (`npm run test:js`, in `tests/js/`):
  `patient-tabs.test.js` (the main script with real Knockout and a fake
  server: opening, switching, parking, markers, the limit dialog, which
  patient tab a request or dialog belongs to, the not-saved mark, the
  cover over a page built for another patient),
  `patient-tabs-look-alike`, `-reload-guard`, `-request-tagging`,
  `-window-lock`, `-refusal-page`. `tabs-visit-history.test.js` (existing)
  needed patient tab stand-ins.
- **E2E** (`et`, a real browser through Selenium),
  `tests/Tests/E2e/PatientTabsTest.php`: switching keeps the hidden
  patient's page; a hidden page's request is refused and marked; the limit
  from the tab bar and from a link inside a page (which steps back); a dialog
  left open across a switch is refused; a hidden page's form post shows
  "Not saved"; a link back to an open patient restores their encounter; the
  misc billing form saves to its own patient and encounter, never to a claim
  left open from the billing report; a page built for another patient in
  this patient's frame is covered, refused, and rebuilt for this patient by
  its Reload button; a hidden patient's page load waits until that patient
  is shown, then goes. The rest of the E2E suite passes with the patient row (after
  the `ACTIVE_TAB` XPath fix).
- **Not automated** (checked by hand with Selenium scripts in the worktree's
  `tmp/`): the window lock between two windows, the reload keys (Chrome under
  WebDriver ignores real reload keys; checked with synthetic key events, and
  a real F5 still wants a check by hand), the New Patient form at the max,
  the look and layout (screenshots, light/dark/compact), and memory.

CI fixes (2026-12-13):
- `v_database` bumped to 596 (`version.php`, `sql/database.sql`), since the
  upgrade script gained statements.
- The endpoint moved into `library/ajax/set_pt.php` as mode `patient_tabs`:
  the legacy-directory check refuses new files under `library/`, and
  `set_pt.php` already hands its `patient_bar_info` mode to a class in
  `src/Tabs` the same way.
- E2E: the CI job also fails on any request that died on an uncaught
  exception. `PatientTabsTest` deleted its fixture patients while a dashboard
  was still loading its cards (they start just after the page loads, and a
  frame refused at the max steps back and loads again), so the clinical
  reminders card found no patient and failed on an empty birth date. The test
  now waits until every frame has been settled for 1.5 s before cleaning up.
  It also waits for the dialog's real page rather than the empty frame
  `dlgopen` creates first.

CodeRabbit review (2026-12-13), fixed:
- A hidden patient's dashboard that finished loading after the switch sent
  its patient and encounters to the patient bar of the patient shown
  (`left_nav.setPatient()`); they now go to that patient's own tab
  (`hiddenPatientTabOf()`).
- `setPid()` writes the tab list, the session's pid and that patient's
  encounter in one session write (`PatientTabService::followMainPid()`), so
  with a session handler that locks a tab switch can't land between them,
  and a link back to an open patient
  restores the encounter that patient's tab kept (its open encounter pages
  still save). E2E: `testALinkBackToAnOpenPatientRestoresTheirEncounter`,
  which fails on the old code.
- Opening a patient tab runs the dashboard's patient check (`ViewEvent`, used
  by the PatientFilter module) before changing anything: 403, and nothing
  about the patient is returned.
- A new patient tab opened on an encounter (Flow Board) opens on it.
- Open, switch and close run one at a time (`oneAtATime()`).
- A close the server did not do keeps the patient's pages.
- Windows: a refused request because another window is in use
  (`X-OpenEMR-Window-Not-In-Use`) locks the window, which also settles two
  windows claiming at the same moment; a failed claim locks with a retry; a
  window still starting up names its patient tab on requests; the lock
  screen takes focus and makes the page behind it inert.
- Patient tabs work from the keyboard (Tab to the shown one, arrow keys,
  Home, End, Enter or Space), and Close is a named button.
- `$v_js_includes` 103, so browsers load the changed scripts.
- `oemr_session_id` is empty when `restore_sessions` is 0.
- The E2E helper `sessionPid()` reads the session's pid, not the tab list.

CodeRabbit, second round (2026-12-13), fixed:
- The first round's late-report fix also caught a link in the page shown to
  another open patient (the server switches, the bar didn't). The pid alone
  can't tell the two apart, and `setPatient()` isn't told which page called,
  so a report about an open patient who isn't shown now goes on that
  patient's tab and asks the server (`followPatientChange(reportedTab)`):
  switched, so the tab row follows with that report; not switched, so it was
  a late hidden page and nothing else happens. Pages the report asks to open
  (`left_nav.loadFrame()`, the dashboard's linked encounter) are held and
  opened only after a switch. `followPatientChange()` runs in turn with the
  other changes. The E2E link-back test now also checks the tab row and bar
  follow (it passed on the first round's code only because it checked the
  session).
- The patient check moved into `PatientTabService`, so every way a patient
  gets a tab asks it: the endpoint's `open` and `setPid()` from any page
  (refused: 403, nothing set).
- Setting the same patient again keeps the session's encounter (a page may
  have set it without telling the tabs); the tab takes it.
- A form posted from a window no longer in use gets the "Not saved" page,
  which also locks that window.
- Patient changes wait until the window has claimed the login
  (`window.oeWindowClaimed`), so none go out naming no window.
- New/Search opens the New Patient form in the shown patient's chart tab
  (`pat`), so closing that patient from the limit dialog would close the
  form. At the max, `navigateTab()` now shows the limit dialog instead of
  opening the form (`patientTabsStopNewPatientForm()`), before anything is
  typed.

CodeRabbit, third round (2026-12-13), fixed:
- The startup list request runs in turn with the other changes, so a late
  answer can't undo a patient opened meanwhile.
- The patient check runs every time a patient is opened or switched to, also
  for a patient already open (what a user may view can change while a tab is
  open).
- `clearPatient()`'s `unset_pid` waits for the window claim too.
- When a refused form post locks the window, the lock screen says that what
  was just sent was not saved (it covers the "Not saved" page).
- `clearPatient()`'s close request (and its answer) runs in turn too (fourth
  round), through `closePatientTabOnServer()` in `patient-tabs.js`, so the
  old `tabs_view_model.js` only calls it.
Answered, not changed: a new patient whose not-yet-existing pid is already on
a PatientFilter blacklist would be saved and then refused.

CI on the second-round commit: the Redis Sentinel E2E job failed in
`EncounterLockedFeeSheetTest` (the session pid read as 0 a second after the
dashboard set it, while the main window's own loads were still running;
`encounter_top.php` then refused the encounter and `forms.php` died on the
login's `''` encounter), and the upgrade-from-5.0.0 job in
`TextTemplateEditorTypingTest` (CKEditor's license check). Both passed on
the previous commit, on the plain apache and nginx jobs of the same commit,
and locally, and both passed on the next run (a4b27b322b), so they were
one-off failures.

Answered, not changed: a failed close isn't announced (the patient's tab and
pages stay, which shows it; no popups by design); moving the one-line
`oemr_session_id` choice out of `library/restoreSession.php` into `src/`.

Answered, not changed (first round): `clearPatient()` doesn't wait for the close (the
patient must leave the screen; a failed close comes back on the next sync);
the limit dialog's Close and the New Patient form (wrong for New/Search,
fixed in the second round below); tying an encounter change to its tab under the lock
(tagged requests from other tabs are already refused; untagged page loads
are the known limitation); the inline script in `new_comprehensive.php`
(small edits to existing inline code in an old file).

### Verified by hand (Selenium, 2026-12-12 and 2026-12-13)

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
  so a second `main.php` load was allowed): a second window of the same login
  locked with "OpenEMR is already open in another window"; "Use OpenEMR in this window" made it the
  window in use and locked the first ("now in use in another window").
  The lock texts showed empty at first because `xl()` returns '' until
  i18next has loaded; they now fall back to English and are re-filled once
  translations load.
- Refresh (2026-12-12, after `prevent_browser_refresh` was retired, with its
  old row still at 2 in the database): the reload shortcuts are cancelled in
  the main window and inside a patient's frame, other keys and pages outside
  the main window are untouched; a second window locks instead of logging the
  session out, and the first window's session stays alive. Chrome under
  WebDriver ignores reload keys even on unguarded pages, so a real F5 being
  blocked still needs a check by hand.
- Limit (2026-12-13, max 2, Phil and Wanda open): a `set_pid` link to a
  third patient clicked inside Wanda's dashboard showed the limit dialog,
  the frame stepped back to her dashboard, session pid and tabs unchanged;
  `set_pt.php` from a frame → 409 with the limit header and the dialog; the
  New Patient form's Create showed the dialog without submitting; a direct
  post to `new_comprehensive_save.php` → 409 and no patient created; the
  dialog's Close closed Phil and the message changed to "You can open
  another patient now."
- Dialogs (2026-12-13): a `dlgopen` dialog opened from Phil's dashboard sent
  Phil's patient tab: 200 while Phil was active, 409 `patient_tab_inactive`
  after switching to Wanda with the dialog still open. A dialog opened from
  the main window (no patient) stayed untagged (200 either way); one opened
  from Wanda's dashboard sent her tab (200).
- Identity cues (2026-12-13, with a temporary test patient Paula Belfort,
  pid 900, DOB 1985-05-05): the bar showed her shape before her name, both in
  her colour; Phil Belford and Paula Belfort both got the look-alike icon
  (Soundex B416), Wanda Moore did not; switching back to Phil changed the
  bar's shape and colour to his. Soundex checked against the standard
  examples (Robert/Rupert R163, Ashcraft A261, Tymczak T522, Pfister P236).
- Not saved (2026-12-13, Phil hidden, Wanda shown): a script request from
  Phil's dashboard → 409 with `X-OpenEMR-Patient-Tab-Refused` = Phil's tab;
  Phil's tab got the red icon, cleared on switching to him. A form post from
  Phil's hidden dashboard → his frame showed the "Not saved" page (tab title
  "Not saved"), his tab got the icon, the session stayed on Wanda; on
  switching back the page was there, and Go Back returned to his dashboard.
  The tab styles' `.tabSpan .fa` rule greyed the coloured tab icons (the
  look-alike icon too); the patient tab rules now outrank it.
- Patient row (2026-12-13, max 4): the row was there from the first paint
  with "No patient open", 47px high empty or with tabs (later 48px full and
  33px compact, see the compact check), so opening a patient
  did not move the tab row (the patient bar appearing still does, as
  before). With Phil, Wanda and Paula open the order stayed as opened while
  switching, the shown one highlighted; Calendar and Message Center fit on
  the tab row at 1500px and 1100px wide. With max 1 there was no row and a
  patient still opened. Patients not shown in plain grey checked in a
  screenshot (Phil, Wanda, Susan; Wanda shown).
- Theme move (2026-12-13): every theme stylesheet (34 built, light, dark,
  solar, manila, colour, compact and RTL variants) has the patient tab rules;
  `style_dark` and `compact_style_solar` compiled the light shades, the rest
  the dark ones. Screenshots in `style_light` (unchanged from before the move)
  and `style_dark` (colours readable, dark text on the shown tab). The limit
  run (max 2) passed again with the dialog built from the Twig templates.
- Screenshots posted to the PR (comment of 2026-12-12; images on the fork
  branch `pr-16162-screenshots`).
- Status comment with new screenshots posted 2026-12-13, and the PR
  description's "Where it stands" brought up to date (history kept).

## Prototype design notes

- **Patient row** (replaced 2026-12-17 by the badge row above the menu; see
  Client: UI). Open patients sat on their own row above the tab row,
  in the order they were opened, the shown one bold and filled with its
  colour; the others plain and grey like the tab row's tabs not shown,
  keeping their coloured shape and top edge. The
  row is there whenever the max is above 1, even with no patient open ("No
  patient open", a placeholder shaped like a tab), and is one tab high in
  either tab layout, so nothing below it moves as patients open and close. The max reaches the page with the template
  (`data-patient-tabs-max` on the `patient-tabs.js` script tag) so the row is
  there from the first paint. With a max of 1 there is no row; the patient
  bar's close button closes the patient, as before.
- **Identity cues.** Each open patient gets a colour and a shape (shapes so
  colour is never the only cue). The palette has no reds or greens, which
  the chart uses for alerts and OK states: blue, dark amber, purple, teal,
  slate, indigo. The shown patient's shape and colour mark the patient tab,
  the name in the patient bar, and the edge of the bar and content area.
  Styles live in `interface/themes/core/patient_tabs.scss`. Light and colour
  themes get the dark shades; a theme that sets `$patient-tab-dark-theme:
  true` before its imports (`style_dark`, `style_solar`) gets lighter shades
  and dark text on the shown patient's tab.
- **Look-alike icon** (`patientsLookAlike()`): two open patients with the
  same or a sound-alike (Soundex) last name, the same birth date, or the same
  first and last initials and birth year both get a small warning icon on
  their patient tab. Passive: no popup.
- **Chart tabs are an explicit list** (`pat`, `enc`, `ens`, `rev`, `pop`, and
  Flow Board `flb_pat_*`); every other tab is shared. The plan's "patient-owned
  by default" rule needs every tab and menu target classified first.
- **Parking renames tabs** (`name~<patientTabId>`) instead of removing them,
  because `navigateTab()`/`tabCloseByName()` find tabs by name and removing a
  tab from the Knockout list destroys its iframe (and the user's work).
- **Pages that set the pid themselves** (about 20 core pages take a
  `set_pid` link, plus `set_pt.php` and module pages) are followed by the
  server: an open patient's tab becomes active, otherwise a new tab opens when
  under the max. At the max, `PatientSessionUtil::setPid()` refuses before
  changing anything (`PatientTabLimitResponse`): a JSON 409 for script
  requests, a short page for frame loads that opens the limit dialog in the
  main window and steps the frame back to the page that linked there. Both
  carry `X-OpenEMR-Patient-Limit`, which `request-tagging.js` watches so
  any script request that hits the limit shows the dialog. A tab is never
  repointed to another patient (that let the tab's other open pages save to
  the new patient). The client follows changes (`followPatientChange()`).
- **New patient at the max**: the form's Create button shows the limit
  dialog (`showPatientLimitIfFull()`) instead of submitting (typed data
  stays), and `new_comprehensive_save.php` refuses before inserting, so a
  patient is never created and then refused.
- **Dialogs carry their opener's patient tab.** `dlgopen` iframes sit in the
  main window, outside every chart tab, so `dlgopen()` calls
  `top.notePatientTabOfDialog(name, window)` as it opens one: the dialog's
  frame name is mapped to the patient tab of the page that opened it, and
  `patientTabIdForWindow()` uses that map for a frame directly in the main
  window. A dialog left open across a switch (draggable, non-modal) is then
  refused like a hidden chart tab. Nested dialogs inherit through their
  opener. A dialog opened from a page with no patient stays untagged.
- **A refused save is shown, not hidden.** The guard's 409 for a patient tab
  that is not active names the tab in `X-OpenEMR-Patient-Tab-Refused`.
  `request-tagging.js` passes that to `notePatientTabRefusal()`, which
  puts a red "not saved" icon on the patient tab until the user switches
  back. A form post (a page load in the hidden frame, tagged by the
  `oe_patient_tab` field) gets `templates/patient_tabs/not_saved.html.twig`:
  "Not saved ... Go back and save it again", with a Go Back button, and the
  page marks the tab itself. No popup either way. Until the hidden-tab saving
  phase, the user re-saves by hand.
- **Untagged requests pass the guard.** Popup windows (`dlgopen` with
  `forceNewWindow`, `window.open`) are outside the main window, so they are
  untagged.
- **`clearPatient()` / `unset_pid` race**: a page that clears the patient and
  immediately opens another (billing report) can have the clear land after
  the open. Pre-existing for the session pid; with patient tabs it can also
  close the newly opened tab.
- **Second login** from another browser tab now replaces the first window's
  session (the login page can no longer expire the httponly cookie from JS).
- `main_screen.php` still accepts the old new-window post (`patientID`);
  nothing in core sends it any more.

## Review feedback (sjpadgett, 2026-12-12)

A colleague's concept review of the prototype (UX/UI, feasibility, other
EHRs). It agrees with the core design: one session holding the open patient
tabs, enforced on the server. Points and our analysis, checked against the
code:

### Other EHRs and the evidence (from the review)

- Epic: one workspace tab per patient, the site sets the max (4 is common).
  CPRS: one patient per instance, CCOW link icon. NextGen Office and
  athenaOne: browser tabs, with published wrong-patient save problems
  (a save went to whichever patient was current); both discourage it.
- Capping open records did not reduce wrong-patient orders (Adelman 2019
  JAMA, 1 vs 4 open; similar 2↔4 studies); the review says the 2024 ONC
  SAFER Patient Identification guide dropped its limit recommendation. So a
  default of 4 that sites can change is fine.
- What did help: re-entering patient identifiers before an order (Adelman
  2013, OR 0.60; a confirm prompt OR 0.84), and a patient photo (review cites
  Salmasian 2020, about 28% lower odds).
- Not yet checked by us: the photo figure and the SAFER claim (sources were
  behind bot checks). Check before citing.
- FHIRcast's multi-tab guidance uses nearly the same model (several contexts
  open, one current, switching away is not closing). Worth noting in the PR
  description.

### Bugs confirmed (all fixed 2026-12-13)

- **At-the-max repoint can write to the wrong patient.** Fixed in b179e6d07c
  differently from the fix proposed below: the server refuses the change
  (see "Brady's decisions"). When a page sets the
  pid itself at the max, the server repoints the active patient tab to the
  new patient. The active tab's other open chart tabs (e.g. an encounter
  form with unsaved work) keep its tab ID, so the guard lets their saves
  through to the new patient. (The review placed the risk in the parked tabs;
  those belong to other tab IDs and are not affected.) Proposed fix: never
  repoint a tab to another patient; in this fallback open a new tab even one
  over the max and tell the user to close a patient. User-initiated opens
  still enforce the max.
- **Similar-name check is narrower than its comment.** Fixed in e7744e15fa. `markSimilarNames()`
  compares last names only; the comment also claims first and last initial
  plus birth year. Widen: same DOB, initials plus birth year, a sound-alike
  last name (Smith/Smyth).
- **Red and green markers** (`#c2185b`, `#2e7d32` in
  `css_patient_tabs.css`) are close to the alert and OK colours used in the
  chart. Swap for blues, purples, teals and ambers. Fixed in e7744e15fa.

### Agreed, cheap (status 2026-12-13 in "Order" below)

- Carry the patient's colour and shape into the name in the patient bar, not
  only the edge bar.
- Show a refused (409) save: mark the patient tab "not saved, switch back"
  until the hidden-tab saving phase exists.
- Tag `dlgopen` dialogs with the patient tab of the frame that opened them;
  covers most chart writes before any fail-closed work. Watch non-modal
  draggable dialogs left open across a switch.
- Replace `alert()`/`confirm()` with modals. The at-the-max modal could list
  the open patients with a Close button each (still the user's choice, so
  within decision 4).
- Use the patient photo in the bar. Already there before this branch: the
  bar shows the patient's photo (Patient Photograph document category) or
  the default placeholder, and follows the active patient. Nothing to do;
  "offer to add one when missing" is optional and not planned.
- Check memory with 4+ parked patients (encounter forms are heavy) on a
  low-end PC before recommending a higher max.

### Needed Brady's decision (all decided 2026-12-13, see below)

1. **Dual monitors.** Clinics often keep Calendar or Flow Board on a second
   monitor as a second window of the same login; the single-window lock
   ends that. Review's proposal: allow secondary windows that never hold a
   patient (Calendar, Flow Board, Messages, Reports, Finder). Opening a
   patient there sends `openPatientTab()` to the main window over the same
   `BroadcastChannel` and brings it forward. Server rule becomes "only the
   main window may send patient-tagged requests or change the pid". Still
   one visible patient. Our view: sound and doable; the main work is the
   server refusing a pid change from a secondary window (pages that set the
   pid themselves). **Decided: future phase.**
2. **Screen space.** With 3 patients at 1500px the tab row already cuts off
   Message Center (screenshot 4). Options: shrink inactive patient tabs as
   the row fills (full name → last name → marker and initials, "+N"
   overflow); move the patient tabs into the patient bar as compact chips;
   collapse shared tabs into a dropdown; an optional vertical rail; keep
   "recent patients" separate from "open patients". Our suggestion: try
   shrinking first, chips if not enough. **Decided: own row above the tab
   row (done, 535d3ec277).**
3. **Re-confirm the patient before high-risk writes** (orders, eRx, signing)
   when more than one patient is open, behind a global, off by default. Fits
   the later phase. **Decided: not planned; revisit if needed.**

### Brady's decisions on the review (2026-12-13)

- **Do now:** the "Agreed, cheap" items and the confirmed bugs.
- **Future phase:** saving from hidden patient tabs, done without popups or
  messages that slow the workflow. This will likely need a robust way to
  carry more than one pid/encounter.
- **Future phase:** dual-monitor support (patient-free secondary windows).
- **Not planned:** re-confirming the patient before high-risk writes. The
  goal is a design robust enough not to need it (enterprise EMRs don't
  prompt), with no unneeded popups, modals or messages. Revisit in the future
  phase if it turns out to be needed.
- **At-the-max repoint fix (decided):** the server refuses the patient change
  itself. When a page asks `setPid()` for a patient who is not open and the
  max is reached, nothing changes (no repoint, no tab over the max) and the
  user sees the limit modal. Covers every caller, including module pages
  (about 20 core pages set the pid from a `set_pid` link, so routing them all
  through `openPatientTab()` is not the fix). New patient: check the limit
  before saving, so a patient is never created and then refused.
- **Limit modal (decided):** the one place a modal is wanted. Shown for every
  way of hitting the max: "You already have the most patients open that you
  can (N). Close a patient to open another." It lists the open patients, each
  with a Close button (unsaved-work check as for the tab's close), so the user
  can make room there. Nothing is closed unless the user chooses it. Replaces
  the `alert()`.
- **Similar-name icon (decided):** widen it (same DOB, initials plus birth
  year, sound-alike last name); stays a passive icon, no popup.
- **Screen space (decided):** all open patients on their own row above the
  main tab row, fixed order, active highlighted; the row is always shown when
  the max is above 1, so the page doesn't jump.

- **Photo (clarified 2026-12-13):** already in the patient bar; no work.
- **Unsaved-work prompt (decided 2026-12-13):** not in this PR. The same
  `confirm()` guards closing an ordinary tab, so a shared modal for all
  three places (and the last `alert()`) is a later, separate PR. (Updated
  later on 2026-12-13: likely in this PR after all, if needed; see "Later
  phases and separate PRs".)

### Order (updated 2026-12-13): all done

1. ~~Wrong-patient repoint fix.~~ Done (b179e6d07c).
2. ~~Tag dialogs.~~ Done (5c0b06dac9).
3. ~~Quick visual fixes: palette, the patient's colour and shape on the name
   in the bar, similar-name check.~~ Done (e7744e15fa).
4. ~~Visible 409 on the patient tab.~~ Done (ddf20de39e).
5. ~~Patient tabs on their own row above the main tabs.~~ Done (535d3ec277);
   patients not shown de-emphasized (4e95cfd8bf, Brady's follow-up).

Photo: already there, no work. Unsaved-work prompt: deferred to a separate
PR (shared modal). Memory check: still to do (see Phases).

## Later phases and separate PRs

Brady, 2026-12-13: the first three below (saving from hidden tabs, dual
monitors, the shared modal) will likely be taken on in this PR, if needed.
Moving the endpoint to a front-controller route is truly a later PR, once
that router exists.

- **Saving from hidden patient tabs** (next phase, below), built on the
  page stamps in "Plan: no wrong-patient writes".
- **Dual monitors**: patient-free secondary windows (Calendar, Flow Board,
  Messages, Reports, Finder) that hand patient opens to the main window over
  `BroadcastChannel`; the server lets only the main window change the pid or
  send patient-tagged requests.
- **Shared modal** (likely this PR, if needed): one OpenEMR modal for the unsaved-work
  prompt in all three places and the last `alert()`.
- **Re-confirmation before high-risk writes**: not planned; revisit only if
  the later phases show a need.

CodeRabbit findings left for later (2026-12-20; fixed ones are in git history):

- **Patient tab requests have no deadline.** A request that never answers
  holds the queue of opens, switches and closes. Needs a timeout, then a
  fresh read of the server's tabs before the next change, as the first may
  have been applied.
- **Edits during a pending close or replace.** The unsaved-work check runs
  before the request; a chart edited while it is in flight can still be
  closed. Make the chart inert while the request runs, and restore it if the
  request fails. Pairs with the shared modal.
- **Direct `set_pid` navigations with Multiple Patient Tabs off** (for
  example `sl_eob_search.php`, `new_comprehensive.php`) replace the patient on
  the server before any unsaved-work prompt can run. Needs those pages to go
  through `openPatientTab()` (as `RTop.location` already does), or the
  replaced patient's unsaved pages kept.
- **The page stamp is read when the header is built**, not when the request
  started; a patient switch that lands in between stamps the page with the
  new patient. Capture the tab set in `interface/globals.php` and update it
  only through `setPid()`.
- **Custom menus without a Worklists menu**: a removed worklist badge comes
  back only from the Worklists menu (or by opening its page some other way).
  Sites with their own menu file should add the Worklists entries.

## Plan: no wrong-patient writes (2026-12-13)

Brady, 2026-12-13: the worst case is OpenEMR mixing patients up; what can
the backend do so that cannot happen, and can hidden tabs autosave safely?
Agreed to write up this plan; it is the design for the hidden-tab saving
phase.

A guarantee of 0% is not possible while thousands of legacy scripts read
"the current patient" from the session. The aim is fail-closed: every write
either proves which patient it is for, or it is refused. The rule enforced:
**a write always goes to the patient the page that sent it was built for.**

### Gaps in the current guard

1. Fail-open: a request with no patient tab tag passes and acts on the
   session's patient. Only XHR, `fetch` and form posts are tagged; page
   loads, popups (their top window is not the main window), `sendBeacon`
   and pages without the tagging script are not. OpenEMR does many GETs
   that change data, so untagged page loads are a real path.
2. The browser decides which patient tab a page belongs to
   (`patientTabIdForWindow()`). A bookkeeping slip there gives the server a
   valid-looking tag.
3. A page load in a hidden frame is built for the *shown* patient. Phil's
   hidden frame loads a page while Wanda is shown: it shows Wanda's data in
   Phil's tab, and after switching back to Phil its saves are tagged with
   Phil's (now active) tab and pass.
4. Pages are not flagged as patient pages on the server. Ownership is the
   tab-name list above, so a patient page opened in a shared tab (e.g.
   `navigateTab(url, 'rep')` for a patient report) is owned by nobody and
   its requests pass untagged.

### 1. Page stamps

- When the server builds a page while a patient is shown, it stamps the
  page with a signed context: session, patient tab, pid, encounter (an HMAC
  over them, keyed per session). The stamp is in a meta tag and a response
  header.
- **Owned by default.** Every page built while a patient is shown gets the
  stamp, except a short list of shared pages that never belong to a
  patient (Calendar, Message Center, Finder, Flow Board, admin and report
  pages, the main screen). The list is kept in one place on the server, or
  each such script declares it before including `globals.php`, the way
  `$sessionAllowWrite` is declared today. The shared list is much shorter
  than a list of patient pages would be.
- **Mistakes fail safe.** A shared page missing from the list gets a stamp;
  after a switch its writes are refused (the visible "not saved" mark). That
  is annoying and gets fixed by adding it to the list; it never writes to
  the wrong patient.
- **Ownership comes from the server.** The tab view reads the stamp of the
  page a tab loaded and assigns the tab to that patient, so
  `PATIENT_CHART_TAB_NAMES` goes away, and a patient report built in the
  `rep` tab is parked with its patient (gap 4).
- **The stamp is sent back on every request from the page**, in place of the
  tab ID the browser worked out (gap 2):
  - XHR/`fetch`: a header, as now.
  - Form posts and GET forms: a field, as now.
  - Page loads: a query parameter added to same-origin link clicks (a
    capture-phase click handler), to `navigateTab()`/frame loads from the
    main window, and to script navigations where the browser's Navigation
    API lets them be caught and re-issued. Whatever navigations remain
    unstamped are covered by the write check below. (Replaced 2026-12-14,
    see slice B in "Where to resume": a hidden frame holds its page loads
    until its patient is shown, through the Navigation API, and nothing is
    added to URLs.)
  - `sendBeacon`: a field in the body.
  - Popups have their own stamped page, so they carry their stamp too.
- **The server checks the stamp:** valid signature, same session, the tab
  still open. A page built for Wanda sends Wanda's stamp from whichever
  frame or popup it is in (gap 3). The browser can also compare a page's
  stamp with the tab it sits in and cover a mismatched page with a "this
  page is for another patient, reload" notice, so a stale page cannot be
  clicked (done 2026-12-14, `checkPatientPage()`).

### 2. Consistency checks on every request

- **The encounter belongs to the patient:** whenever a request has both, the
  encounter's `form_encounter.pid` must equal the pid. Refuse otherwise.
- **A pid in the request matches the stamp:** a `pid`/`set_pid` parameter
  that differs from the stamped patient is refused, unless it is a
  deliberate patient switch through the patient tabs.
- **One pid for the whole request:** the request's pid comes from its stamp,
  not from re-reading the session. Each request reads the session once
  (`read_and_close`), but a handler that reopens it to write would read it
  again and could see a switch made meanwhile.

### 3. A write check in the database layer (any HTTP method)

Since GETs change data, blocking cannot depend on the method. Both database
layers already pass every statement through one wrapper each (ADODB's
`ADODB_mysqli_log::Execute()` and the DBAL logging middleware, which feed
`EventAuditLogger::auditSQLEvent()`). A check before execution there:

- When more than one patient is open and the request has no valid stamp
  (and is not a shared page), an INSERT/UPDATE/DELETE/REPLACE on patient
  data (tables with a `pid` column, plus a list of the rest, such as
  `forms` and the `form_*` tables, which key on encounter) is refused.
  Reads still run, so pages still render.
- Rolled out log-only first: each unstamped write is logged with its script
  and table. That log is the inventory of legacy pages to fix; enforcement
  starts when it is empty.
- The audit log also records the request's stamped pid, so a row written
  for a different pid can be flagged afterwards (detection, as a second
  line).

### 4. Saving from hidden tabs (autosave)

Instead of refusing a request whose stamp names a hidden tab that is still
open, the server runs it as that tab's patient:

- **For that request only:** `$pid`, `$encounter` and the session's
  pid/encounter are set from the stamp in memory. The core session is
  opened read-only, so nothing is saved and the shown patient does not
  change.
- **No session writes:** `setPid`/`setEncounter`/`updateSession` during such
  a request throw and the request is refused, so a hidden page can never
  switch the shown patient.
- **Audit logging** reads the overridden pid, so it names the right patient.
- **Endpoint by endpoint:** only endpoints marked safe run this way, first
  encounter form saves, notes and dashboard card refreshes, each with a test
  that its write lands on the stamped patient while another patient is
  shown. Everything else keeps the 409 and the "not saved" mark; the list
  grows over time.
- A request from a closed tab is still refused.

What can still go wrong afterwards is a handler that takes its patient from
somewhere other than the request's patient; the checks in 2 and the
detection in 3 are aimed at that.

### 5. The session's pid/encounter plumbing

"The current patient" is kept in several copies: the patient tab list, the
session's `pid`/`encounter`, the globals `$pid`/`$encounter`, and
`OEGlobalsBag`'s `pid`/`encounter`. Brady, 2026-12-13: fix the places that
let these drift apart now, and refactor the rest with the page stamps.

Fixed (2026-12-13, with tests):

1. **`setEncounter()` could give one patient's encounter to another.** It
   wrote the session's encounter, then in a second session write gave it to
   whichever tab was active by then, without checking the patient. A switch
   landing in between left Phil's tab and the session with Wanda's
   encounter. Now `PatientTabService::setMainEncounter()` does both in one
   write, only while the session's patient is still the request's (else
   `PatientChangedDuringRequest`: the session, now the other patient's, is
   left alone and the request goes on with its own patient and encounter,
   logged; callers set the encounter after saving, so a refusal would call a
   finished save "not saved" (CodeRabbit)), and refuses an
   encounter that `form_encounter` gives to another patient
   (`EncounterNotForPatient`, 403). A number that is no encounter (0, or the
   date `setEncounter(0)` falls back to) is kept as before. Isolated tests in
   `PatientTabServiceTest`. The link paths (`demographics.php`,
   `encounter_top.php`) already refused a mismatched pair through
   `EncounterSensitivityGuard::mayOpen()`; this covers the callers that do
   not check first (eye_mag, gad7, telehealth, new encounter save) and the
   mid-request switch.
2. **Direct writes of the session's pid/encounter went around the tabs.**
   `interface/forms/eye_mag/new.php` and the fax/SMS module's
   `AppDispatch::openRequestedPatient()` set the session's `pid` directly
   (the session's patient then differed from the active tab, so a request
   tagged with the active tab acted on another patient); now `setPid()`.
   `demographics.php` (link encounter), `gad7/save.php` and eye_mag set the
   encounter directly (the tab kept an old one and brought it back on the
   next switch); now `setEncounter()`.
3. **The misc billing form kept its claim in session keys** (`billpid`,
   `billencounter`), set when the billing report opened the form and
   cleared only by a save. A form left unsaved made a later save of another
   patient's misc billing form go to the claim's patient and encounter
   (older than this PR; several open patients made it likelier). Now the
   claim's patient and encounter go with the form, in its address
   (`bill_pid`, `bill_encounter`), and the save checks them as opening it did: the
   encounter is the patient's, the patient check (`ViewEvent`), and the
   encounter's sensitivity. An existing form must also be that patient's
   and encounter's. E2E test in `PatientTabsTest` (fails with the old code:
   the first patient's save went to the stale claim).

Planned with the page stamps:

4. **The tab list as the single source.** Only `PatientTabService` writes
   the session's `pid`/`encounter`, in the same write as the tab list. A
   custom PHPStan rule refuses direct session writes of `pid`/`encounter`
   elsewhere, and `globals.php` checks at the start of each request that
   the session's pid/encounter equal the active tab's; a mismatch is logged
   and refused.
5. **One patient for the whole request.** A read-only `PatientContext`
   (pid, encounter, patient tab), built once in `globals.php` after the
   guard; `$pid`, `$encounter`, `OEGlobalsBag` and
   `PatientSessionUtil::getPid()` read it. Today `getPid()` reads the session
   object, which sees fresh data after any session write in the request, so
   a handler can start on one patient and finish on another. Also where
   hidden-tab autosave sets its patient, and where the database write check
   reads the request's patient.
6. **Per-patient state belongs to the tab**, the form, or a key by pid, not
   to a plain session key every open patient shares (`billpid` above;
   `therapy_group`, `alert_notify_pid`). Cleaned up as the database write
   check's log turns them up.

The session write itself is locked against two requests at once (file
sessions, and `LockingRedisSessionHandler`), but correctness must not rely
on that; see the next section.

### 6. No reliance on the session lock

Brady, 2026-12-13: what if the session can't be relied on to lock? Agreed:
the lock may keep the tab row and the session in step, but which patient a
write goes to must come from something an unlocked session cannot corrupt.

How an unlocked session breaks: PHP writes the whole session as one blob,
last writer wins. Two requests that each read the session, change
different keys and write it back: the later one puts back every key as it
read them. An unrelated session write (e.g. `disablePreviousNameAdds`) can
so undo a patient switch, putting the tab list, `pid` and `encounter` back
to the old patient. The "written together" fix in 5 assumes nobody writes
between the read and the write.

Where the lock stands today:
- File sessions lock.
- The Sentinel Redis path (`LockingRedisSessionHandler`) locks and fails
  closed: if it cannot get the lock in time it throws rather than going on
  unlocked. But a request that runs past the lock's TTL (60 s by default)
  lets another request take it, and a Sentinel failover can lose a lock not
  yet copied to the replica. Rare, not zero.
- A raw `session.save_handler = redis` in php.ini does not lock at all (it
  is already unsupported for HA).

The design, so the lock does not decide correctness:

1. **Page stamps make each write carry its own patient** (1 above). The
   stamp is signed when the page is built and never changes, so a lost
   session update cannot change where a page's writes go. If a lost update
   leaves the session on the wrong patient, the worst case is a page built
   for that patient: it shows that patient, carries that patient's stamp
   and saves to that patient, so what the user sees and where it saves
   always match. The browser sees the stamp does not match the tab the page
   is in and covers it with a reload notice: a glitch, not a mix-up.
   Further, frame loads can name the tab they are loading for, and the
   server builds the page for that tab's patient rather than the session's
   current one, so the session's current patient stops mattering.
2. **The patient tab list moves from the session into the database**, e.g.
   a table keyed by login session: one row per open tab (unique session +
   pid) and a row for the active tab with a version. Each transition is a
   row change in a transaction, or a compare-and-swap on the version.
   InnoDB row locks work whatever the session handler is, and an unrelated
   session write cannot undo a switch. Needs a schema change (upgrade SQL,
   a `v_database` bump).
3. **The session's `pid`/`encounter` are a derived copy**, written only from
   the tab list in the same transition. Each request takes its patient from
   its stamp (the per-request `PatientContext`, 5.5), not from the session;
   unstamped writes are refused once the database write check (3) is
   enforced.
4. **Drift is detected and refused.** At the start of a request, if the
   session's `pid` differs from the active tab in the database, log it,
   refuse the request and resync from the database. A lost update becomes
   one refused request, never a save to the wrong patient.
5. **Operators are warned.** The session health check
   (`src/Health/Check/SessionCheck.php`) flags a session handler that does
   not lock when more than one patient may be open (`gbl_pt_max_open` > 1).
   A warning only; 1 to 4 are what keep writes right.

**Removed when the tab list moves to the database** (Brady, 2026-12-13):
what was added only because the session lock made it work, so no setup
behaves differently depending on its session handler. Not the rest of the
session code, and not the checks that do not depend on the lock.

- `PatientTabService`'s read-modify-write of the tab list through
  `SessionUtil::updateSession()` (open, activate, close, `followMainPid()`,
  `setMainEncounter()`): the transitions become database transactions, and
  the session's `pid`/`encounter` a copy written from them.
- The "session's patient is still the request's" check in
  `setMainEncounter()`, with `PatientChangedDuringRequest` and its handling
  in `EncounterSessionUtil::setEncounter()`: the request's patient comes from
  its stamp, and the database transaction compares against the active tab.
- The "written together, so a switch can't land between them" claims in
  comments and here.

Stays: the check that an encounter is its patient's
(`EncounterNotForPatient`), routing direct session writes through
`setPid()`/`setEncounter()`, the misc billing form's claim in its address,
and `PatientTabGuard::refusedTab()` (the drift check will use it).

Order: page stamps first (they make writes correct with or without the
lock), then the tab list in the database, then the drift check, then the
health check. The fixes in 5 still help where the lock exists; with the
stamps they are no longer what correctness rests on.

### Order

1. Page stamps, checked by the server (replaces the browser's tab IDs);
   tab ownership from the stamp.
2. The encounter and pid consistency checks.
3. The database write check, log-only.
4. Hidden-tab autosave for the first marked endpoints.
5. The database write check enforced, once the log from 3 is empty.

The plumbing refactors (4 and 5 of "The session's pid/encounter plumbing")
go with step 1; 6 goes with step 3's log. "No reliance on the session lock"
follows its own order: its page stamps are step 1, the tab list in the
database and the drift check come after step 2, and the health check any
time.

1, 2 and 4 are the hidden-tab saving phase planned for this PR. 5 depends
on how many legacy pages the log turns up.

## Open questions

- **Where the patient tabs endpoint should live (follow-up).** It is served
  today as mode `patient_tabs` of `library/ajax/set_pt.php`, a workaround:
  the legacy-directory policy (#14764) refuses a new
  `library/ajax/patient_tabs.php` (a repository admin can override that by
  approving the PR), and there is no router yet. The intended home is a
  route on the `public/index.php` front controller
  (`docs/architecture/front-controller.md`), e.g. `POST /patient-tabs/{action}`
  to `PatientTabsEndpoint`, with no entry-point file. That router is still a
  commented "future scope" in `public/index.php`, and web servers do not yet
  send every request through the front controller, so it cannot be used
  today. `apis/dispatch.php` is not the place either: it is the REST/FHIR
  doorway, and the patient tabs are the browser session's own state. The
  endpoint is already a class taking the request and session, so moving it to
  a route needs no change to it; a good first route for the PR that builds
  the router. Brady, 2026-12-13: keep the `set_pt.php` mode for this PR and
  track the move here.

- Which pages go on the shared (never a patient) list for the page stamps.
  Menu entries that require a patient (`"requirement"` > 0 in
  `standard.json`) all open in chart tabs already, except Group Details
  (`gdg`, therapy groups) and Ensora eRx (no target); `navigateTab` callers
  and `RTop` links still need a pass.
- Coordinate with David Eschelbacher, author of the current patient bar /
  new-window UI.
