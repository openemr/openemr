# OpenEMR events

Core reaches a module by dispatching an event, and a module reaches core by subscribing
to one. Core dispatches an event that carries its inputs, listeners add to it or change
it, and core uses what comes back. If no listener is subscribed, core behaves as if no module were
installed. The reasons for this design are in
[docs/architecture/README.md](../architecture/README.md) and the
[Module/Core Boundaries](../../AGENTS.md#modulecore-boundaries) section of AGENTS.md.

This page shows how to use events. [catalog.md](catalog.md) lists every event class
with its event names, every place core dispatches it, the methods a listener can call,
and in-tree listeners you can copy from.

The catalog is generated from the source; don't edit it by hand. The generator is a
dev tool in [`tools/event-catalog/`](../../tools/event-catalog/), not part of a release.
Run it from the project root after `composer install` (it needs no database):

```bash
php tools/event-catalog/bin/generate-event-catalog.php          # rewrite catalog.md
php tools/event-catalog/bin/generate-event-catalog.php --check  # exit 1 if it is stale
```

The generator runs only in a git checkout of the repository, not on an installed site.
Release packages leave out `tools/`, its classes load only through `autoload-dev` (so a
`composer install --no-dev` site can't find them), and it lists the files to scan with
`git ls-files`. A site's own modules appear only if their code is tracked in the checkout
it runs in. To see a site's events, read `catalog.md`; it describes the code, not the site.

The [Refresh event catalog](../../.github/workflows/refresh-event-catalog.yml) workflow
runs it on the first day of each quarter, and on demand, and opens a pull request when
the catalog has changed.

A fact the code can't show, such as an event that core fires from Twig, goes in
[catalog-notes.yaml](catalog-notes.yaml). The generator prints it under the class.

## Getting the dispatcher

OpenEMR uses the Symfony EventDispatcher. One dispatcher serves the whole request, and
it belongs to the kernel.

| Where your code runs | How to get it |
|---|---|
| A custom module's `openemr.bootstrap.php` | `$eventDispatcher` is already in scope, and so is `$classLoader`; these two are the supported variables. `ModulesApplication::loadCustomModule()` includes the file inside a method, so `$module` (the module's row) and `$this` are visible too, but they are internal and may change. |
| Classes in a module or in core | Inject the dispatcher through the constructor. A class that only dispatches can take `Symfony\Contracts\EventDispatcher\EventDispatcherInterface`; a class that calls `addListener()` or `addSubscriber()` needs `Symfony\Component\EventDispatcher\EventDispatcherInterface`, because the Contracts interface declares only `dispatch()`. Legacy code without a constructor to inject into can call `OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()`. |
| A Laminas (`zend_modules`) module | Register a subscriber in the module's `module.config.php` and attach it in `Module.php`. `Carecoordination\Listener\CCDAEventsSubscriber` is the example. |

Custom modules are loaded in `ModulesApplication::bootstrapCustomModules()`
(`src/Core/ModulesApplication.php`), in `mod_ui_order` order, and only when
`modules.mod_active = 1`. If `openemr.bootstrap.php` throws, the exception is logged and
the module is skipped. It doesn't break the page. After every module has loaded, core
dispatches `modules.loaded` (`ModuleLoadEvents`).

## Listening

Use a closure or callable for a listener or two:

```php
use OpenEMR\Events\Patient\PatientCreatedEvent;

$eventDispatcher->addListener(
    PatientCreatedEvent::EVENT_HANDLE,
    function (PatientCreatedEvent $event): void {
        $patient = $event->getPatientData();
        // ...
    }
);
```

For more than a couple, write a subscriber class:

```php
use OpenEMR\Events\Patient\PatientUpdatedEvent;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class MyModuleSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            MenuEvent::MENU_UPDATE => 'addMenuItem',
            PatientUpdatedEvent::EVENT_HANDLE => ['onPatientUpdated', 10], // priority 10
        ];
    }
    // ...
}

$eventDispatcher->addSubscriber(new MyModuleSubscriber(/* dependencies */));
```

Always subscribe using the class constant (`PatientCreatedEvent::EVENT_HANDLE`), not
the string it holds. The constant is the contract, and a rename then shows up as an
error instead of a listener that quietly stops firing.

Listeners with a higher priority run first; the default is 0. A listener can call
`$event->stopPropagation()` to stop lower-priority listeners from running. Only do that
when your module really is replacing the default behaviour, such as `CodeImportEvent`,
where core's own handler is registered at `PRIORITY_CORE_FALLBACK` (-100).

## Kinds of event

The names don't follow one convention, so work out which kind an event is from its API
in the catalog.

### 1. Notification (after the fact)

Something has been saved. The event carries the data, and core ignores any changes you
make to it.

`patient.created`, `patient.updated`, `patient.updated.aux`, `user.created`,
`user.updated`, `facility.created`, `facility.updated`, `appointment.set`,
`service.save.post`, `service.delete.post`, `patient.portal-credentials.update.post`,
`external_codes.installed.post`, `core.upgrade.sql.post`, `modules.loaded`,
`billing.payment.action.*`, `referral.direct_notice`.

Some events fire *before* the work but only tell you it's about to happen; their data
can't change the outcome: `service.delete.pre`, `patient.before-created-aux` (the raw form `$_POST`), `patient.portal-credentials.update.pre`,
`core.upgrade.sql.pre`, `external_codes.installed.pre`.

### 2. Before a write (can change the data)

Core dispatches the event, reads the data back from it, and saves what it gets. Use the
setter (`setPatientData()`, `setSaveData()`, `setComponents()`) to change what gets
written.

`patient.before-created`, `patient.before-updated`,
`service.save.pre`, `cda.component.pre.parse`.

> `service.save.pre`/`.post` and `service.delete.pre`/`.post` are shared by every
> service that dispatches them (Insurance, Encounter, Patient Issues, Social History,
> Vitals, Questionnaire Response, SDOH history, Patient Tracker, Appointment delete). Check
> `$event->getService()` before acting.

### 3. Value filter (return a changed value)

Core passes a value in, listeners replace it or add to it, and core uses the result.

| Event | What you filter |
|---|---|
| `html.head.script.filter` / `html.head.style.filter` (`ScriptFilterEvent`, `StyleFilterEvent`) | The extra JS/CSS URLs `Header::setupHeader()` adds to every page. Check `getPageName()` / `getContextArgument('script_name')` so you only add to the pages you need. |
| `logo.filter.url` | Logo paths |
| `sanitize.isWhiteFile.*` | Allowed upload MIME types, and the accept/reject decision for each file |
| `code_import_types.filter`, `code_types.import` | Code sets the importer offers, and the import itself |
| `openemr.command-runner.filter` | Console commands |
| `encounter.load_form_filter` | Which file an encounter form loads from (lets a module supply a form) |
| `patient.document.tree.view.filter` | The document category tree |
| `patient.portal-credentials.filter`, `patientReport.filter.portal.twig.data`, `home.filter.portal.healthsnapshot.twig.data`, `home.appointment.filter` | Twig data for the portal and for portal credentials |
| `duplicate_patient_report_columns.filter`, `patientFinder.registerColumns`, `patientFinder.enrichRows` | Columns, and row data, in the duplicate-patient report and the patient finder |
| `postcalendar_userapi_pcGetEvents.filter`, `calendar.customFilter` | Calendar events |
| `restConfig.route_map.create`, `restapi.service.get`, `api.scope.get-supported-scopes`, `api.route.security.check` | REST/FHIR routes, the service class behind a resource, OAuth scopes, and per-route security |
| `core.twig.environment.create` | The Twig `Environment` (add extensions, globals, template paths) |
| `events.core.page` (`TemplatePageEvent`) | The Twig template a page renders and its variables |
| `menu.update` / `menu.restrict`, `patient.menu.update` / `patient.menu.restrict`, `menu.render` (`EncounterMenuEvent`) | The main menu, the patient menu, and the encounter form menu |
| `globals.initialized` | The globals metadata. This is how a module adds its own Admin > Config section. |

### 4. SQL filter (`AbstractBoundFilterEvent`)

`appointments.customFilter`, `patientFinder.customFilter` and `patientSelect.customFilter`
hand the listener a `BoundFilter`. Set a WHERE fragment and its bound values; core ANDs
it into the query. Three rules:

- **Keep what is already there.** Another module may have set a clause first.
  `setFilterClause()` replaces the clause, but `addBoundValue()` appends, so a plain
  replace leaves the earlier module's values bound to your placeholders. Wrap the
  existing clause and add yours after it, so the values stay in placeholder order.
- **Parenthesize your clause.** The appointments query adds it as `AND <clause>`
  without parentheses, so `a OR b` would escape the date and patient restrictions.
- **Use the query's table aliases.** Each query has its own. `appointments.customFilter`
  runs inside `fetchEvents()` (`library/appointments.inc.php`), which joins
  `patient_data` as `p`, so a bare `patient_data.pid` is an unknown column there.

For `appointments.customFilter`:

```php
$filter = $event->getBoundFilter();
$filter->setFilterClause(
    '(' . $filter->getFilterClause() . ') AND (p.pid IN (SELECT pid FROM my_table WHERE flag = ?))'
);
$filter->addBoundValue(1);
```

The clause starts as `1`, so with no other module this is `(1) AND (...)`. Always use `?`
placeholders: the clause goes straight into core's SQL. Check the query behind any other
filter event for its aliases before you copy this.

### 5. Render (echo at an insertion point)

Core dispatches these while it is writing the page. Whatever the listener echoes appears
at that spot. Escape everything (`text()`, `attr()`, `js_escape()`), and render through
Twig where you can.

Main tabbed shell (`main.body.render.pre|nav|post`), patient demographics
(`patientDemographics.render.*`, `section.render`), encounter form list
(`forms.encounter.list.render.pre|post`), appointment dialog (`appointment.render.*`),
patient report, documents and messaging action buttons (`*.actions.render.*`,
`*.javascript.load.*`), user edit (`user.edit.render.before|after`), page heading
(`oemrui.page.header.render`), and the portal dashboard (`home.*.render.*`,
`home.dashboard.inject.card`).

The patient summary cards (`patientSummaryCard.render`) are the exception: don't echo.
Add `RenderModel` objects with `addAppendedData()` / `addPrependedData()`.

### 6. Hand-off (a module does the work)

Core asks a module to perform a task it can't do itself: store or fetch a document
somewhere else (`documents.remote.storage.location`,
`remote.document.retrieve.location`), view or create a C-CDA (`patient.ccda.view`,
`patient.ccda.create`), send a lab order (`lab.transmit`, `dorn.*`), or send a
notification (`sendNotification.service.*`). A one-time notification is the only
`sendNotification.*` name core dispatches. `messaging.service_inbox` and
`messages.fax_attachment.view` let a module provide the fax/SMS inbox views.

## Gotchas

- **Some payloads are `GenericEvent`.** Core dispatches the names in
  `PatientReportEvent` and `PatientDocumentEvent` with a plain
  `Symfony\Component\EventDispatcher\GenericEvent`, not with those classes. The portal
  `RenderEvent` names come from Twig's `fireEvent()` and also pass a `GenericEvent`.
  If your listener is type-hinted to the named class, it throws a `TypeError`.
- **Twig templates can dispatch events.** `{{ fireEvent('name', {data}) }}`
  (`src/Common/Twig/TwigExtension.php`) dispatches a `GenericEvent` and inserts whatever
  the listeners echo. Only `templates/portal/home.html.twig` uses it today.
- **Some events have no class.** `FhirQuestionnaireResponseService` dispatches
  `fhir.questionnaire_response.pre_insert` and `fhir.questionnaire_response.search` as
  string names with a `GenericEvent`.
- **The REST API runs on Symfony HttpKernel events.** `KernelEvents::REQUEST`,
  `RESPONSE`, `VIEW`, `EXCEPTION` and `TERMINATE` go through core subscribers in
  `src/RestControllers/Subscriber/`, and the priority order matters: site setup at 100,
  authorization at 50, routes extension at 40, CORS at 25. To extend the API, use
  `restConfig.route_map.create` and the other `RestApiExtend` events. Don't add
  KernelEvents listeners.
- **Some events are declared but never fired.** Nothing in the tree dispatches
  `EncounterButtonEvent` (`button.render`), `DornLabEvent::GEN_BARCODE`,
  `RenderPharmacySectionEvent::RENDER_JAVASCRIPT`, or the
  `SendNotificationEvent` names `SEND_NOTIFICATION_BY_SERVICE` and `*_UNIVERSAL`. The
  fax/SMS module listens for `sendNotification.send`, but nothing dispatches it.
  `AppointmentJavascriptEventNames` is the name of a browser `CustomEvent`, not a PHP
  event.
- **Some names are used twice.** `PatientCreatedEvent` is dispatched both by
  `PatientService::databaseInsert()` and by `PatientCreatedEventNotifier`, so make
  listeners idempotent. `TemplatePageEvent` is dispatched under `events.core.page` and,
  by the SMART/OAuth controllers, under its class name.
- **Don't exit or die in a listener,** and don't swallow `\Error`s (see AGENTS.md, Error
  Handling). An exception thrown by a listener stops the request or the save that
  triggered it.
- **Check ACLs yourself.** An event doesn't mean the current user may see or change the
  data it carries.
- **Watch for patient data in logs.** Lifecycle events carry full `patient_data` rows.

## Adding a new event to core

1. Put the class in `src/Events/<Area>/`, extending `Symfony\Contracts\EventDispatcher\Event`.
   Give it a `public const EVENT_NAME` (or `EVENT_HANDLE`) and typed getters. Make it
   `final` and readonly where that fits. Add setters only for the values you mean to let
   listeners change.
2. Dispatch the class itself, not a `GenericEvent` under its name:
   `$event = $dispatcher->dispatch(new MyEvent(...), MyEvent::EVENT_NAME);` then read
   the result back from `$event`.
3. Give each insertion point its own name (`…render.pre`, `…render.post`), not one
   trailing name; see `StyleFilterEvent`.
4. Check that core behaves exactly the same with no listener subscribed.
5. Regenerate [catalog.md](catalog.md) with `php tools/event-catalog/bin/generate-event-catalog.php`,
   and add a note to [catalog-notes.yaml](catalog-notes.yaml) if listeners need to know
   something the code doesn't show.
