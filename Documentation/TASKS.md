# Clinical Task Manager

How to set up OpenEMR's task list for a practice, how staff use it day to day, and how modules
and API clients work with it.

Applies to OpenEMR 8.7.0 (development). The design is RFC
[#15721](https://github.com/openemr/openemr/issues/15721).

## Contents

- [At a glance](#at-a-glance)
- [Setup for administrators](#setup-for-administrators)
  - [Turn the task list on or off](#turn-the-task-list-on-or-off)
  - [Who sees what](#who-sees-what)
  - [Queues](#queues)
  - [Escalation](#escalation)
  - [Automatic tasks](#automatic-tasks)
  - [Task templates](#task-templates)
  - [The background sweep](#the-background-sweep)
- [Daily use](#daily-use)
  - [Views and filters](#views-and-filters)
  - [Making a task](#making-a-task)
  - [Working a task](#working-a-task)
  - [Repeating tasks](#repeating-tasks)
  - [Snooze, return and put back](#snooze-return-and-put-back)
  - [New marks and updates](#new-marks-and-updates)
  - [Bulk changes](#bulk-changes)
  - [Out of office](#out-of-office)
  - [The queue report](#the-queue-report)
  - [The patient dashboard](#the-patient-dashboard)
- [For modules](#for-modules)
- [The FHIR Task API](#the-fhir-task-api)
- [Known limits](#known-limits)

## At a glance

| What | Where |
|---|---|
| The task list | **Tasks** in the main menu, or the Tasks button on the tab bar |
| Queue setup, escalation, automatic tasks, templates | **Admin > Task Queues** |
| The queues themselves (names, order, retiring one) | **Admin > Forms > Lists**, list *Task Queues* |
| Turning the whole feature off | **Admin > Config > Features > Disable Tasks** |
| The background sweep | **Reports > Services > Background Services**, *Task Escalation, Repeats and Automatic Tasks* |
| A patient's open tasks | The **Tasks** card on the patient dashboard |

A task has a description, an optional patient, a priority (routine, urgent, ASAP, STAT), an
optional due date, a status, and either an owner (a user) or a queue, or both. Every change and
every note is kept in the task's history, with who made it and when.

Tasks are stored as FHIR Tasks, in the same store that referrals and questionnaire assignments
already use. The task list is the staff-facing side of that store.

## Setup for administrators

### Turn the task list on or off

The task list is on by default. **Admin > Config > Features > Disable Tasks** turns it off, which
removes:
- the Tasks page, its menu items, the tab bar count and the dashboard card
- the background sweep's task work
- modules' task requests, which are refused

The FHIR Task API stays on either way, because referrals and questionnaires use it.

### Who sees what

There is no new permission (ACO). A patient's tasks follow **patients/med**, as the FHIR Task API
does. Office tasks, which are for no patient, follow **patients/notes**, as Messages does. At each:

| Grant | Can |
|---|---|
| `view` | See tasks and their history |
| `addonly` | Also add tasks and notes |
| `write` | Also take, move along, hand off, reschedule and close tasks |

The **Task Queues** page needs **admin/users**. It works for administrators who have no task access
of their own.

Searching for a patient in the new-task form also needs **patients/demo**.

### Queues

A queue is a shared pile of work, such as Front Desk, Nursing, Providers, Medical Records or
Billing. A task in a queue with no owner waits there until someone takes it.

- **Create, rename or retire queues** in **Admin > Forms > Lists**, list *Task Queues*. Retiring a
  queue (unchecking it) stops new tasks going there. Tasks already in it keep it.
- **Choose who works a queue** on **Admin > Task Queues**. Staff can also pick their own queues
  under **Queues I work** on the task list.

A user's inbox holds their own tasks, plus the untaken tasks in the queues they work.

### Escalation

Escalation is off until an administrator sets it on a queue. On **Admin > Task Queues**, give a
queue:
- a **wait** in hours
- optionally, a **queue to escalate to**

A task in that queue that is overdue for longer than the wait goes up one priority step: routine,
then urgent, then ASAP, then STAT. A task that is STAT and still overdue moves off whoever had it
and into the escalation queue, where someone takes it again. Each step waits the queue's wait
again.

Escalation skips:
- tasks on hold
- tasks owned outside the practice, such as a referral's recipient

The task's history shows each step as made by OpenEMR, with the reason.

A queue can't escalate to a queue that escalates back to it, directly or through others, so a task
can't go round in a loop.

### Automatic tasks

OpenEMR can open tasks on its own. Each kind is off by default and is turned on separately on
**Admin > Task Queues**, under **Automatic tasks**, each with a queue for the tasks no one in
particular gets.

Once a kind is on, only what arrives afterwards gets a task. Nothing already in the system does.
The exception is renew tasks for patient flags: they are for every answer about to lapse,
including answers given before the kind was turned on, and those that lapsed in the last 30 days.

| Kind | Opens | Goes to | Closes itself when |
|---|---|---|---|
| Results waiting for review | One task per result, urgent when any value is abnormal, linking to the result | The ordering provider, or the chosen queue when that provider isn't a user here | The result is marked reviewed |
| What patients send for review | One task per request from the portal or a patient app, linking to where it's reviewed | The chosen queue | The request is approved or denied (or cancelled, if it's withdrawn) |
| Portal messages from patients | One task per secure message a patient sends to a staff member. It says only to read the message: the subject and text stay in the mailbox | The staff member it was sent to, or the chosen queue when that person has left. A message to anyone who was never a user opens no task | The message is read, answered or marked done (or cancelled, if it's deleted) |
| Patient flags | One task when a patient is given a flag answer ticked on the card. Opening the task shows the flag, the answer and what to do (the answer's action text) | The chosen queue | The flag is given another answer or cleared (cancelled) |
| Patient flags, about to lapse | One **Renew** task per answer that lapses within the card's days ahead, or lapsed in the last 30 days | The chosen queue | The flag is answered again with a new lapse date (or cancelled, if it's cleared or answered with no lapse date) |

A result that arrives routine and later gets an abnormal value has its task raised to urgent.

For patient flags, the card lists every answer of the active flags and you tick the ones that call
for a task. Only someone who may set up Patient Flags (Administration > Practice) sees and changes
those answers; others who manage queues can still turn the source on or off and set its queue.
Giving a patient the same answer again while its task is open doesn't open a second.
A flag limited to some users (one with an ACO) is never listed and never opens a task. A flag
task's text doesn't name the flag: its panel reads the flag when it is opened, and shows it only to
those who may see the flag. So limiting a flag later hides it in its tasks too, and stops new
ones. If the flag is answered away and back again before its task closes, the task stays open. A
flag task opens as soon as the flag is
saved; renew tasks open with the sweep. Leave **Days ahead** empty or 0 for no renew tasks.

### Task templates

A template is a ready-made task: what it asks for, its priority, queue, due date (in N days) and
repeat. Set templates up on **Admin > Task Queues**, under **Task templates**. Staff choose one
under **Start from** in the new-task form, then change anything before saving.

### The background sweep

The *Task Escalation, Repeats and Automatic Tasks* background service (`Task_Sweep`) runs every
five minutes. It:
- escalates overdue tasks
- makes the next copy of a repeating task that was closed outside the task list, for example
  through the FHIR API
- opens and closes automatic tasks

Every change it makes is made at the version of the task it read. A change a person makes in the
meantime wins.

A run reads the task settings once and keeps them still until it ends: saving a queue's setup or an
automatic-task source on the *Task queues* page, or the *Task Queues* list in **Administration >
Lists**, waits for a run in progress (up to 15 seconds). If the run is still going, nothing is saved
and the page says to try again in a minute. While a save is in progress, the run is deferred: the
background services report it as `deferred`, not `executed`, and the next run, five minutes on, does
the work.

## Daily use

### Views and filters

The tabs across the top choose whose tasks are shown:

| View | Shows |
|---|---|
| **My inbox** | Your tasks, plus the untaken tasks in the queues you work |
| **Mine** | Only tasks you own |
| **Snoozed** | Your snoozed tasks, until their day comes |
| **I asked for** | Tasks you requested |
| **Everyone** | All the tasks you may see |

Under the tabs you can:
- filter by open or done, by due (today or overdue), by queue and by patient
- search the description, or a patient's name or ID
- sort from the column headers: priority (the default, most pressing first), due date, patient,
  newest or last changed

Each queue button shows how many tasks wait to be taken there and how many are overdue.

The list refreshes itself every two minutes, unless you're typing or have tasks checked. Changes
save in the background, and the list redraws in place without losing your scroll position.

### Making a task

**New task** opens the form. Give it a description, and optionally:
- a patient, or none for an office task
- a priority
- a due date
- an owner, a queue, or both (a task with neither is yours)
- a repeat

### Working a task

Open a task to see its history and its actions. Which actions you see depends on the task's status
and your permission:

| Action | Does |
|---|---|
| **Take** | Makes the task yours |
| **Start** | Marks it in progress |
| **Put on hold** / **Resume** | Pauses it, with a reason, and picks it up again |
| **Done** | Completes it |
| **Cancel task** | Cancels it, with a reason |
| **Reassign** | Hands it to another user, another queue, or both, with a handoff note |
| **Reschedule** | Changes its priority, due date or repeat |
| **What needs to be done**, then **Save** | Changes what it asks for. The old wording stays in the history |
| **Add note** | Adds a note to the history |

Referral tasks, which an outside organization owns, and questionnaire tasks, which a patient owns,
show in the list and take notes. Their status changes where it belongs, not here.

### Repeating tasks

A task can repeat every day, week, two weeks, month, three months or year. Closing it, as done or
cancelled, makes the next copy for the same patient, owner and queue, due one interval on. The new
copy is never already overdue, so there is only ever one open copy of a series. A task marked
`entered-in-error` (through the API) was never real work, so it makes no copy: marked so after it
was closed but before its copy was made, it ends the series.

Months are calendar months. A monthly, three-monthly or yearly series keeps the day of the month it
was set on: in a shorter month it falls on that month's last day, then goes back to its own day
(the 30th, February 28, March 30). A series on the 31st falls on each month's last day. Moving
the due date to another day, on the task list or through the API, puts the series on that day; a
series with no due date is on the day it was closed. A series made before this was kept has no day
stored: its next copy takes the day from its current due date (January 30 gives the 30th, so March
30 after February 28). One already due on a month's last day when it is copied keeps the last-day
rule, so a series that had reached February 28 goes on to March 31, until its due date is moved. A copy made later by the sweep still goes back
to whoever closed the task, when the series has no requester of its own. The next
copy is made from the closed task as it was saved, together with taking the repeat off it, so a
change saved through the API at the same moment is either in the copy or makes the sweep copy the
task again a few minutes later.

### Snooze, return and put back

- **Snooze** hides a task from My inbox and Mine until a day you choose. It waits under
  **Snoozed**, and **Wake it now** brings it back early. Its status doesn't change.
- **Return to sender** sends an open task back to the user who asked for it, as a new request,
  with why.
- **Put back** returns a task you took to its queue in one click.

### New marks and updates

- A task someone else made or changed since you last saw it is **New** to you. It shows in bold
  with a *New* badge, is counted at the top, and is listed by the *New to me* filter. Opening it, or
  changing it yourself, marks it seen. **Mark as new** undoes that; a task you had open as you
  marked it stays new. Each note and change recorded with its revision counts on its own: a note
  you add doesn't hide a change someone else made before it. Two exceptions: an API change the
  history doesn't record, such as an output, and history from before revisions were kept. Neither
  has a revision of its own, so a note you add after it does hide it.
- **Updates** are tasks you asked for that someone else completed, cancelled, refused or marked
  failed in the last 14 days, whose closing you haven't seen. They are counted at the top, linked to a list of their own,
  and added to the tab bar's count. A note added after you saw the closing makes the task New but
  doesn't make it an update again. Two exceptions: a closing from before revisions were kept falls
  back to the New rule, so a later note by someone else you haven't seen brings it back; and
  **Mark as new** on a recent closing brings it back to Updates.

### Bulk changes

Check several tasks to take them, mark them done, put them back, snooze them, reassign them, or
mark them read or new, all with one note. Each change is made at the version the list showed, so a
task someone changed in the meantime is left alone. The page says how many changed and how many
were left alone, and warns when some were saved but something told about the change, such as an
add-on module, failed.

### Out of office

Under **Out of office** on the task list, name who covers your tasks, and from which day through
which. On those days your tasks, and the untaken tasks in your queues, also appear in the covering
user's inbox. Both of you see a note saying so.

### The queue report

**Report** on the task list shows, for each queue:
- open work: open, waiting to be taken, overdue, and the oldest open task
- work done in the last 30 days, and its average time from made to done

It counts only the tasks you may see.

### The patient dashboard

The **Tasks** card on a patient's dashboard, above **Messages**, lists up to five of that
patient's open tasks, most pressing first. Its title counts all of them, and a red badge counts
the overdue ones. With no open tasks it is one line. It links to the patient's tasks in the list,
and to a new task for the patient.

To leave the card off the dashboard, select **Tasks** in **Hide selected cards on patient
dashboard** (Administration > Config > Appearance).

## For modules

A module asks staff to do something by dispatching `OpenEMR\Events\Task\TaskRequestedEvent` with
its own key and a `NewTask`:

```php
$event = new TaskRequestedEvent('weno:refill:8812', new NewTask('Refill request: lisinopril 10 mg', $pid, queue: 'nursing'));
$dispatcher->dispatch($event, TaskRequestedEvent::EVENT_NAME);
$taskUuid = $event->taskUuid; // null, with $event->refusal set, if it couldn't be stored
```

- **The key** is the module's name, a colon, and its own id for the work. Core opens one task per
  key. Dispatching again with the same key finds that task instead of opening a second, so a retry
  is safe.
- **Core's own keys** (`result:`, `app-request:`, `portal-request:`, and the `core/` keys for
  portal messages and patient flags) aren't available to modules. A module's own key can't start
  with `core/`, so the newer sources never take over a module's existing tasks.

When the work is dealt with in the module, dispatch `TaskResolvedEvent` to close the task:

```php
$event = new TaskResolvedEvent('weno:refill:8812', TaskStatus::Completed);
$dispatcher->dispatch($event, TaskResolvedEvent::EVENT_NAME);
```

Dispatch both after the module's own transaction commits. Core tells task listeners only after a
commit, so a dispatch inside a transaction throws a `LogicException` before the task is written, and
the module's whole save rolls back, even with no listeners.

Core also dispatches `TaskCreatedEvent` and `TaskChangedEvent` after a task is saved, through
`FailOpenEventDispatch`, which calls each listener on its own. A listener that fails with a
`RuntimeException` can't undo the save and doesn't stop the other listeners: it is logged with the
listener's name, and the task list says the change was saved but something told about it failed, so
no one makes it again. That includes the next copy of a repeating task closed from the list. A task a
module opens or closes, and a copy the sweep makes, have no list to warn: their failures are only
logged. A `LogicException` or `\Error` is a defect in the listener and propagates.

## The FHIR Task API

Tasks are FHIR R4 Tasks at `/fhir/Task` (search, read, create and update), behind **patients/med**.

| Task list | FHIR Task |
|---|---|
| Patient | `Task.for` (required) |
| Owner | `Task.owner` |
| Requester | `Task.requester` |
| Priority | `Task.priority` |
| Due date | `Task.restriction.period.end` |
| Notes | `Task.note`, for staff clients only |

The queue a task waits in, and a snooze, are the task list's own and aren't in the resource. A
client reads and writes only the due date in `Task.restriction`. A PUT whose `restriction` is an
object with no `period.end` clears the due date, so a client must not send a snooze as
`period.start`.

- **Office tasks**, which have no patient, aren't served by the API. They are left out of search
  and read, and an update of one answers 404. They stay in the task list, behind
  **patients/notes**.
- **Notes** are left out of `Task.note` for a patient's app, and for a client limited to an address
  book entry. Staff write them for each other.
- **A PUT without `Task.restriction`**, or with `"restriction": null`, keeps the due date, so a
  client written before that element was kept doesn't erase what staff set. A `restriction` object
  without `period.end` clears it.
- **Updates are version-checked.** Send `If-Match` with the version you read, and a stale version
  answers 412.

## Known limits

These are tracked as follow-ups. What sets off each one is given with it.

- A save whose database commit fails without an error can report success, though nothing was
  saved. That save is lost. It needs the commit itself to fail, for example the connection dropping
  at that moment. The cause is the transaction helper every OpenEMR save uses, so the
  fix is in core ([#16257](https://github.com/openemr/openemr/issues/16257), which
  [#16224](https://github.com/openemr/openemr/pull/16224) fixes once it's merged).

The rest don't lose data:

- A result or patient request whose save takes more than one sweep (about five minutes) to commit
  never gets an automatic task. Each sweep reads again the rows since the sweep before, which
  covers a save that commits a little late but not one that takes longer. The result or request
  itself is stored as usual and shows where it always does; only its task is missing. It needs a
  save held open that long, for example by a long lock wait
  ([#16259](https://github.com/openemr/openemr/issues/16259)).
- A module listener with a bug, failing with a logic error after a save, shows an error although
  the change was saved. A listener's ordinary failure is reported as saved with a warning instead
  ([#16258](https://github.com/openemr/openemr/issues/16258)).
