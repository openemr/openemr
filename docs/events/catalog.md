# OpenEMR event catalog

Generated from the source at commit `967d29f457`. Line numbers drift as the code changes; the class and constant names are the stable contract. See [README.md](README.md) for how to listen to these events.

For each event: the class, the event names it is dispatched under (constant → string value), every place core dispatches it, the public API a listener can call, and the in-tree listeners that use it (useful as working examples).

## Index by event name

| Event name (string) | Constant | Dispatched |
|---|---|---|
| `api.route.security.check` | [`RestApiExtend\RestApiSecurityCheckEvent::EVENT_HANDLE`](#restapiextendrestapisecuritycheckevent) | 1 site |
| `api.scope.get-supported-scopes` | [`RestApiExtend\RestApiScopeEvent::EVENT_TYPE_GET_SUPPORTED_SCOPES`](#restapiextendrestapiscopeevent) | 1 site |
| `appointment.render.action-bar.before` | [`Appointments\AppointmentRenderEvent::RENDER_BEFORE_ACTION_BAR`](#appointmentsappointmentrenderevent) | 1 site |
| `appointment.render.below.patient` | [`Appointments\AppointmentRenderEvent::RENDER_BELOW_PATIENT`](#appointmentsappointmentrenderevent) | 1 site |
| `appointment.render.javascript` | [`Appointments\AppointmentRenderEvent::RENDER_JAVASCRIPT`](#appointmentsappointmentrenderevent) | 1 site |
| `appointment.set` | [`Appointments\AppointmentSetEvent::EVENT_HANDLE`](#appointmentsappointmentsetevent) | 4 sites |
| `appointments.customFilter` | [`Appointments\AppointmentsFilterEvent::EVENT_HANDLE`](#appointmentsappointmentsfilterevent) | 1 site |
| `billing.payment.action.delete.payment` | [`Billing\Payments\DeletePayment::ACTION_DELETE_PAYMENT`](#billingpaymentsdeletepayment) | 1 site |
| `billing.payment.action.post.front.payment` | [`Billing\Payments\PostFrontPayment::ACTION_POST_FRONT_PAYMENT`](#billingpaymentspostfrontpayment) | 1 site |
| `button.render` | [`Encounter\EncounterButtonEvent::BUTTON_RENDER`](#encounterencounterbuttonevent) | **not by core** |
| `calendar.customFilter` | [`Appointments\CalendarFilterEvent::EVENT_HANDLE`](#appointmentscalendarfilterevent) | 1 site |
| `cda.component.post.parse` | [`CDA\CDAPostParseEvent::EVENT_HANDLE`](#cdacdapostparseevent) | 2 sites |
| `cda.component.pre.parse` | [`CDA\CDAPreParseEvent::EVENT_HANDLE`](#cdacdapreparseevent) | 1 site |
| `code_import_types.filter` | [`Codes\CodeImportSupportedTypeFilterEvent::EVENT_NAME`](#codescodeimportsupportedtypefilterevent) | 1 site |
| `code_types.import` | [`Codes\CodeImportEvent::EVENT_NAME`](#codescodeimportevent) | 1 site |
| `core.twig.environment.create` | [`Core\TwigEnvironmentEvent::EVENT_CREATED`](#coretwigenvironmentevent) | 1 site |
| `core.upgrade.sql.post` | [`Core\SQLUpgradeEvent::EVENT_UPGRADE_POST`](#coresqlupgradeevent) | 1 site |
| `core.upgrade.sql.pre` | [`Core\SQLUpgradeEvent::EVENT_UPGRADE_PRE`](#coresqlupgradeevent) | 1 site |
| `documents.actions.render.fax.anchor` | [`PatientDocuments\PatientDocumentEvent::ACTIONS_RENDER_FAX_ANCHOR`](#patientdocumentspatientdocumentevent) | 1 site |
| `documents.javascript.fax.dialog` | [`PatientDocuments\PatientDocumentEvent::JAVASCRIPT_READY_FAX_DIALOG`](#patientdocumentspatientdocumentevent) | 1 site |
| `documents.remote.storage.location` | [`PatientDocuments\PatientDocumentStoreOffsite::REMOTE_STORAGE_LOCATION`](#patientdocumentspatientdocumentstoreoffsite) | 1 site |
| `dorn.gen_barcode` | [`Services\DornLabEvent::GEN_BARCODE`](#servicesdornlabevent) | **not by core** |
| `dorn.gen_hl7_order` | [`Services\DornLabEvent::GEN_HL7_ORDER`](#servicesdornlabevent) | 1 site |
| `dorn.send_order` | [`Services\DornLabEvent::SEND_ORDER`](#servicesdornlabevent) | 1 site |
| `duplicate_patient_report_columns.filter` | [`Patient\DuplicatePatientReportColumnsEvent::EVENT_NAME`](#patientduplicatepatientreportcolumnsevent) | 1 site |
| `encounter.load_form_filter` | [`Encounter\LoadEncounterFormFilterEvent::EVENT_NAME`](#encounterloadencounterformfilterevent) | 1 site |
| `events.core.page` | [`Core\TemplatePageEvent::RENDER_EVENT`](#coretemplatepageevent) | 4 sites |
| `external_codes.installed.post` | [`Codes\CodeTypeInstalledEvent::EVENT_INSTALLED_POST`](#codescodetypeinstalledevent) | 6 sites |
| `external_codes.installed.pre` | [`Codes\CodeTypeInstalledEvent::EVENT_INSTALLED_PRE`](#codescodetypeinstalledevent) | 4 sites |
| `external_codes.register` | [`Codes\ExternalCodesCreatedEvent::EVENT_HANDLE`](#codesexternalcodescreatedevent) | 1 site |
| `facility.created` | [`Facility\FacilityCreatedEvent::EVENT_HANDLE`](#facilityfacilitycreatedevent) | 1 site |
| `facility.updated` | [`Facility\FacilityUpdatedEvent::EVENT_HANDLE`](#facilityfacilityupdatedevent) | 1 site |
| `forms.encounter.list.render.post` | [`Encounter\EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_POST`](#encounterencounterformslistrenderevent) | 1 site |
| `forms.encounter.list.render.pre` | [`Encounter\EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_PRE`](#encounterencounterformslistrenderevent) | 1 site |
| `globals.initialized` | [`Globals\GlobalsInitializedEvent::EVENT_HANDLE`](#globalsglobalsinitializedevent) | 1 site |
| `home.appointment.filter` | [`PatientPortal\AppointmentFilterEvent::EVENT_NAME`](#patientportalappointmentfilterevent) | 2 sites |
| `home.dashboard.inject.card` | [`PatientPortal\RenderEvent::EVENT_DASHBOARD_INJECT_CARD`](#patientportalrenderevent) | 4 sites (Twig) |
| `home.dashboard.render.scripts` | [`PatientPortal\RenderEvent::EVENT_DASHBOARD_RENDER_SCRIPTS`](#patientportalrenderevent) | 4 sites (Twig) |
| `home.filter.portal.healthsnapshot.twig.data` | [`PatientReport\PatientReportFilterEvent::FILTER_PORTAL_HEALTHSNAPSHOT_TWIG_DATA`](#patientreportpatientreportfilterevent) | 1 site |
| `home.scripts.render.pre` | [`PatientPortal\RenderEvent::EVENT_SCRIPTS_RENDER_PRE`](#patientportalrenderevent) | 4 sites (Twig) |
| `home.section.render.post` | [`PatientPortal\RenderEvent::EVENT_SECTION_RENDER_POST`](#patientportalrenderevent) | 4 sites (Twig) |
| `html.head.script.filter` | [`Core\ScriptFilterEvent::EVENT_NAME`](#corescriptfilterevent) | 3 sites |
| `html.head.style.filter` | [`Core\StyleFilterEvent::EVENT_NAME`](#corestylefilterevent) | 3 sites |
| `lab.post_order_load` | [`Services\QuestLabTransmitEvent::EVENT_LAB_POST_ORDER_LOAD`](#servicesquestlabtransmitevent) | 1 site |
| `lab.transmit` | [`Services\QuestLabTransmitEvent::EVENT_LAB_TRANSMIT`](#servicesquestlabtransmitevent) | 1 site |
| `logo.filter.url` | [`Services\LogoFilterEvent::EVENT_NAME`](#serviceslogofilterevent) | 1 site |
| `main.body.render.nav` | [`Main\Tabs\RenderEvent::EVENT_BODY_RENDER_NAV`](#maintabsrenderevent) | 1 site |
| `main.body.render.post` | [`Main\Tabs\RenderEvent::EVENT_BODY_RENDER_POST`](#maintabsrenderevent) | 1 site |
| `main.body.render.pre` | [`Main\Tabs\RenderEvent::EVENT_BODY_RENDER_PRE`](#maintabsrenderevent) | 1 site |
| `menu.render` | [`Encounter\EncounterMenuEvent::MENU_RENDER`](#encounterencountermenuevent) | 1 site |
| `menu.restrict` | [`Menu\MenuEvent::MENU_RESTRICT`](#menumenuevent) | 1 site |
| `menu.update` | [`Menu\MenuEvent::MENU_UPDATE`](#menumenuevent) | 1 site |
| `messages.fax_attachment.view` | [`Messaging\FaxAttachmentViewEvent::EVENT_NAME`](#messagingfaxattachmentviewevent) | 1 site |
| `messaging.service_inbox` | [`Messaging\ServiceInboxEvent::EVENT_NAME`](#messagingserviceinboxevent) | 1 site |
| `modules.loaded` | [`Core\ModuleLoadEvents::MODULES_LOADED`](#coremoduleloadevents) | 1 site |
| `oemrui.page.header.render` | [`UserInterface\PageHeadingRenderEvent::EVENT_PAGE_HEADING_RENDER`](#userinterfacepageheadingrenderevent) | 1 site |
| `openemr.appointment.add_edit_event.close.before` | [`Appointments\AppointmentDialogCloseEvent::EVENT_NAME`](#appointmentsappointmentdialogcloseevent) | 1 site |
| `openemr.command-runner.filter` | [`Command\CommandRunnerFilterEvent::EVENT_NAME`](#commandcommandrunnerfilterevent) | 1 site |
| `openemr:appointment:patient:set` | [`Appointments\AppointmentJavascriptEventNames::APPOINTMENT_PATIENT_SET_EVENT`](#appointmentsappointmentjavascripteventnames) | browser event |
| `patient.before-created` | [`Patient\BeforePatientCreatedEvent::EVENT_HANDLE`](#patientbeforepatientcreatedevent) | 1 site |
| `patient.before-created-aux` | [`Patient\PatientBeforeCreatedAuxEvent::EVENT_HANDLE`](#patientpatientbeforecreatedauxevent) | 1 site |
| `patient.before-updated` | [`Patient\BeforePatientUpdatedEvent::EVENT_HANDLE`](#patientbeforepatientupdatedevent) | 1 site |
| `patient.ccda.create` | [`PatientDocuments\PatientDocumentCreateCCDAEvent::EVENT_NAME_CCDA_CREATE`](#patientdocumentspatientdocumentcreateccdaevent) | 1 site |
| `patient.ccda.view` | [`PatientDocuments\PatientDocumentViewCCDAEvent::EVENT_NAME`](#patientdocumentspatientdocumentviewccdaevent) | 1 site |
| `patient.created` | [`Patient\PatientCreatedEvent::EVENT_HANDLE`](#patientpatientcreatedevent) | 2 sites |
| `patient.document.tree.view.filter` | [`PatientDocuments\PatientDocumentTreeViewFilterEvent::EVENT_NAME`](#patientdocumentspatientdocumenttreeviewfilterevent) | 1 site |
| `patient.menu.restrict` | [`Menu\PatientMenuEvent::MENU_RESTRICT`](#menupatientmenuevent) | 1 site |
| `patient.menu.update` | [`Menu\PatientMenuEvent::MENU_UPDATE`](#menupatientmenuevent) | 1 site |
| `patient.portal-credentials.filter` | [`Patient\Summary\PortalCredentialsTemplateDataFilterEvent::EVENT_HANDLE`](#patientsummaryportalcredentialstemplatedatafilterevent) | 1 site |
| `patient.portal-credentials.update.post` | [`Patient\Summary\PortalCredentialsUpdatedEvent::EVENT_UPDATE_POST`](#patientsummaryportalcredentialsupdatedevent) | 1 site |
| `patient.portal-credentials.update.pre` | [`Patient\Summary\PortalCredentialsUpdatedEvent::EVENT_UPDATE_PRE`](#patientsummaryportalcredentialsupdatedevent) | 1 site |
| `patient.updated` | [`Patient\PatientUpdatedEvent::EVENT_HANDLE`](#patientpatientupdatedevent) | 1 site |
| `patient.updated.aux` | [`Patient\PatientUpdatedEventAux::EVENT_HANDLE`](#patientpatientupdatedeventaux) | 1 site |
| `patientDemographics.render.after.selected.pharmacy` | [`PatientDemographics\RenderPharmacySectionEvent::RENDER_AFTER_SELECTED_PHARMACY_SECTION`](#patientdemographicsrenderpharmacysectionevent) | 1 site |
| `patientDemographics.render.javascript` | [`PatientDemographics\RenderPharmacySectionEvent::RENDER_JAVASCRIPT`](#patientdemographicsrenderpharmacysectionevent) | **not by core** |
| `patientDemographics.render.post_page_load` | [`PatientDemographics\RenderEvent::EVENT_RENDER_POST_PAGELOAD`](#patientdemographicsrenderevent) | 1 site |
| `patientDemographics.render.section.after` | [`PatientDemographics\RenderEvent::EVENT_SECTION_LIST_RENDER_AFTER`](#patientdemographicsrenderevent) | 1 site |
| `patientDemographics.render.section.after.pharmacy` | [`PatientDemographics\RenderPharmacySectionEvent::RENDER_AFTER_PHARMACY_SECTION`](#patientdemographicsrenderpharmacysectionevent) | 1 site |
| `patientDemographics.render.section.before` | [`PatientDemographics\RenderEvent::EVENT_SECTION_LIST_RENDER_BEFORE`](#patientdemographicsrenderevent) | 1 site |
| `patientDemographics.render.section.top` | [`PatientDemographics\RenderEvent::EVENT_SECTION_LIST_RENDER_TOP`](#patientdemographicsrenderevent) | 1 site |
| `patientDemographics.update` | [`PatientDemographics\UpdateEvent::EVENT_HANDLE`](#patientdemographicsupdateevent) | 2 sites |
| `patientDemographics.view` | [`PatientDemographics\ViewEvent::EVENT_HANDLE`](#patientdemographicsviewevent) | 1 site |
| `patientFinder.customFilter` | [`PatientFinder\PatientFinderFilterEvent::EVENT_HANDLE`](#patientfinderpatientfinderfilterevent) | 2 sites |
| `patientFinder.enrichRows` | [`PatientFinder\PatientFinderRowEnrichEvent::EVENT_HANDLE`](#patientfinderpatientfinderrowenrichevent) | 1 site |
| `patientFinder.registerColumns` | [`PatientFinder\PatientFinderColumnRegistrationEvent::EVENT_HANDLE`](#patientfinderpatientfindercolumnregistrationevent) | 2 sites |
| `patientReport.actions.render.post` | [`PatientReport\PatientReportEvent::ACTIONS_RENDER_POST`](#patientreportpatientreportevent) | 1 site |
| `patientReport.filter.portal.twig.data` | [`PatientReport\PatientReportFilterEvent::FILTER_PORTAL_TWIG_DATA`](#patientreportpatientreportfilterevent) | 1 site |
| `patientReport.javascript.load.post` | [`PatientReport\PatientReportEvent::JAVASCRIPT_READY_POST`](#patientreportpatientreportevent) | 1 site |
| `patientSelect.customFilter` | [`PatientSelect\PatientSelectFilterEvent::EVENT_HANDLE`](#patientselectpatientselectfilterevent) | 1 site |
| `patientSummaryCard.render` | [`Patient\Summary\Card\RenderEvent::EVENT_HANDLE`](#patientsummarycardrenderevent) | 21 sites |
| `postcalendar_userapi_pcGetEvents.filter` | [`Appointments\CalendarUserGetEventsFilter::EVENT_NAME`](#appointmentscalendarusergeteventsfilter) | 1 site |
| `referral.direct_notice` | [`Referral\ReferralDirectNoticeEvent::EVENT_NAME`](#referralreferraldirectnoticeevent) | 1 site |
| `remote.document.retrieve.location` | [`PatientDocuments\PatientRetrieveOffsiteDocument::REMOTE_DOCUMENT_LOCATION`](#patientdocumentspatientretrieveoffsitedocument) | 1 site |
| `restConfig.route_map.create` | [`RestApiExtend\RestApiCreateEvent::EVENT_HANDLE`](#restapiextendrestapicreateevent) | 3 sites |
| `restapi.service.get` | [`RestApiExtend\RestApiResourceServiceEvent::EVENT_HANDLE`](#restapiextendrestapiresourceserviceevent) | 1 site |
| `sanitize.isWhiteFile.filterIsAccepted` | [`Core\Sanitize\IsAcceptedFileFilterEvent::EVENT_FILTER_IS_ACCEPTED_FILE`](#coresanitizeisacceptedfilefilterevent) | 1 site |
| `sanitize.isWhiteFile.getAcceptedList` | [`Core\Sanitize\IsAcceptedFileFilterEvent::EVENT_GET_ACCEPTED_LIST`](#coresanitizeisacceptedfilefilterevent) | 1 site |
| `section.render` | [`Patient\Summary\Card\SectionEvent::EVENT_HANDLE`](#patientsummarycardsectionevent) | 2 sites |
| `sendNotification.actions.render.post` | [`Messaging\SendNotificationEvent::ACTIONS_RENDER_NOTIFICATION_POST`](#messagingsendnotificationevent) | 2 sites |
| `sendNotification.actions.render.universal` | [`Messaging\SendNotificationEvent::ACTIONS_RENDER_NOTIFICATION_UNIVERSAL`](#messagingsendnotificationevent) | **not by core** |
| `sendNotification.javascript.load.post` | [`Messaging\SendNotificationEvent::JAVASCRIPT_READY_NOTIFICATION_POST`](#messagingsendnotificationevent) | 2 sites |
| `sendNotification.javascript.load.universal` | [`Messaging\SendNotificationEvent::JAVASCRIPT_LOAD_NOTIFICATION_UNIVERSAL`](#messagingsendnotificationevent) | **not by core** |
| `sendNotification.send` | [`Messaging\SendNotificationEvent::SEND_NOTIFICATION_BY_SERVICE`](#messagingsendnotificationevent) | **not by core** |
| `sendNotification.service.onetime` | [`Messaging\SendNotificationEvent::SEND_NOTIFICATION_SERVICE_ONETIME`](#messagingsendnotificationevent) | 1 site |
| `sendNotification.service.universal.onetime` | [`Messaging\SendNotificationEvent::SEND_NOTIFICATION_SERVICE_UNIVERSAL_ONETIME`](#messagingsendnotificationevent) | 1 site |
| `sendSMS.actions.render.post` | [`Messaging\SendSmsEvent::ACTIONS_RENDER_SMS_POST`](#messagingsendsmsevent) | 1 site |
| `sendSMS.javascript.load.post` | [`Messaging\SendSmsEvent::JAVASCRIPT_READY_SMS_POST`](#messagingsendsmsevent) | 1 site |
| `service.delete.post` | [`Services\ServiceDeleteEvent::EVENT_POST_DELETE`](#servicesservicedeleteevent) | 1 site |
| `service.delete.pre` | [`Services\ServiceDeleteEvent::EVENT_PRE_DELETE`](#servicesservicedeleteevent) | 1 site |
| `service.save.post` | [`Services\ServiceSaveEvent::EVENT_POST_SAVE`](#servicesservicesaveevent) | 7 sites |
| `service.save.pre` | [`Services\ServiceSaveEvent::EVENT_PRE_SAVE`](#servicesservicesaveevent) | 6 sites |
| `user.created` | [`User\UserCreatedEvent::EVENT_HANDLE`](#userusercreatedevent) | 1 site |
| `user.edit.render.after` | [`User\UserEditRenderEvent::EVENT_USER_EDIT_RENDER_AFTER`](#userusereditrenderevent) | 2 sites |
| `user.edit.render.before` | [`User\UserEditRenderEvent::EVENT_USER_EDIT_RENDER_BEFORE`](#userusereditrenderevent) | 2 sites |
| `user.updated` | [`User\UserUpdatedEvent::EVENT_HANDLE`](#useruserupdatedevent) | 1 site |

## Appointments

### Appointments\\AppointmentDialogCloseEvent

`OpenEMR\Events\Appointments\AppointmentDialogCloseEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/AppointmentDialogCloseEvent.php:19`](../../src/Events/Appointments/AppointmentDialogCloseEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `openemr.appointment.add_edit_event.close.before` | [`interface/main/calendar/add_edit_event.php:849`](../../interface/main/calendar/add_edit_event.php#L849) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct()`
- `setAppointmentId($pc_eid)`
- `getAppointmentId()`
- `getDialogAction()`
- `setDialogAction($dialog_action)`

</details>

### Appointments\\AppointmentJavascriptEventNames

`OpenEMR\Events\Appointments\AppointmentJavascriptEventNames` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/AppointmentJavascriptEventNames.php:18`](../../src/Events/Appointments/AppointmentJavascriptEventNames.php#L18)

**Note:** Not a PHP event. The constant is the name of a browser `CustomEvent` that `add_edit_event.php` fires on the appointment form when a patient is picked; listen with `addEventListener("openemr:appointment:patient:set", …)`. `event.detail` carries `form`, `pid` and the patient data.

| Constant | Name | Dispatched in |
|---|---|---|
| `APPOINTMENT_PATIENT_SET_EVENT` | `openemr:appointment:patient:set` | see note |

### Appointments\\AppointmentRenderEvent

`OpenEMR\Events\Appointments\AppointmentRenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/AppointmentRenderEvent.php:24`](../../src/Events/Appointments/AppointmentRenderEvent.php#L24)

> Event object for know what type of appointment has been set on the calendar

| Constant | Name | Dispatched in |
|---|---|---|
| `RENDER_JAVASCRIPT` | `appointment.render.javascript` | [`interface/main/calendar/add_edit_event.php:1144`](../../interface/main/calendar/add_edit_event.php#L1144) `(file scope)` |
| `RENDER_BELOW_PATIENT` | `appointment.render.below.patient` | [`interface/main/calendar/add_edit_event.php:1306`](../../interface/main/calendar/add_edit_event.php#L1306) `(file scope)` |
| `RENDER_BEFORE_ACTION_BAR` | `appointment.render.action-bar.before` | [`interface/main/calendar/add_edit_event.php:1621`](../../interface/main/calendar/add_edit_event.php#L1621) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($appt)`
- `getAppt(): array`

</details>

In-tree module examples: `RENDER_JAVASCRIPT` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:70`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L70); `RENDER_BELOW_PATIENT` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:71`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L71); `RENDER_BELOW_PATIENT` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:72`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L72)

### Appointments\\AppointmentSetEvent

`OpenEMR\Events\Appointments\AppointmentSetEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/AppointmentSetEvent.php:25`](../../src/Events/Appointments/AppointmentSetEvent.php#L25)

> Event object for know what type of appointment has been set on the calendar

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `appointment.set` | [`interface/main/calendar/add_edit_event.php:815`](../../interface/main/calendar/add_edit_event.php#L815) `(file scope)`<br>[`interface/main/calendar/add_edit_event.php:825`](../../interface/main/calendar/add_edit_event.php#L825) `(file scope)`<br>[`src/Appointment/FlowBoard/FlowBoardDetailChange.php:101`](../../src/Appointment/FlowBoard/FlowBoardDetailChange.php#L101) `Appointment\FlowBoard\FlowBoardDetailChange::apply`<br>[`src/Appointment/Reschedule/AppointmentSetNotice.php:56`](../../src/Appointment/Reschedule/AppointmentSetNotice.php#L56) `Appointment\Reschedule\AppointmentSetNotice::announce` |

<details><summary>Listener API</summary>

- property `$eid`
- `__construct($post)`
- `givenAppointmentData(): array`
- `setEventId($eid)`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php:194`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php#L194)

### Appointments\\AppointmentsFilterEvent

`OpenEMR\Events\Appointments\AppointmentsFilterEvent` — extends `AbstractBoundFilterEvent` — [`src/Events/Appointments/AppointmentsFilterEvent.php:22`](../../src/Events/Appointments/AppointmentsFilterEvent.php#L22)

> Event object for creating custom appointment filters, affecting the queries for patient tracker

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `appointments.customFilter` | [`library/appointments.inc.php:145`](../../library/appointments.inc.php#L145) `fetchEvents()` |

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/zend_modules/module/PatientFilter/Module.php:73`](../../interface/modules/zend_modules/module/PatientFilter/Module.php#L73)

### Appointments\\CalendarFilterEvent

`OpenEMR\Events\Appointments\CalendarFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/CalendarFilterEvent.php:22`](../../src/Events/Appointments/CalendarFilterEvent.php#L22)

> Event object for creating custom filters on calendar events

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `calendar.customFilter` | [`interface/main/calendar/modules/PostCalendar/pnuserapi.php:1148`](../../interface/main/calendar/modules/PostCalendar/pnuserapi.php#L1148) `postcalendar_userapi_pcQueryEvents()` |

<details><summary>Listener API</summary>

- `getCustomWhereFilter()` — Get an string representing the calendar event filter
- `setCustomWhereFilter($customWhereFilter)`

</details>

### Appointments\\CalendarUserGetEventsFilter

`OpenEMR\Events\Appointments\CalendarUserGetEventsFilter` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Appointments/CalendarUserGetEventsFilter.php:20`](../../src/Events/Appointments/CalendarUserGetEventsFilter.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `postcalendar_userapi_pcGetEvents.filter` | [`interface/main/calendar/modules/PostCalendar/pnuserapi.php:1603`](../../interface/main/calendar/modules/PostCalendar/pnuserapi.php#L1603) `postcalendar_userapi_pcGetEvents()` |

<details><summary>Listener API</summary>

- `getEventsByDays(): array`
- `setEventsByDays(array $eventsByDays): Appointments\CalendarUserGetEventsFilter`
- `getViewType(): ?string`
- `setViewType(?string $viewType): Appointments\CalendarUserGetEventsFilter`
- `getKeywords(): ?string`
- `setKeywords(?string $keywords): Appointments\CalendarUserGetEventsFilter`
- `getCategory(): ?string`
- `setCategory(?string $category): Appointments\CalendarUserGetEventsFilter`
- `getStartDate(): ?string`
- `setStartDate(?string $startDate): Appointments\CalendarUserGetEventsFilter`
- `getEndDate(): ?string`
- `setEndDate(?string $endDate): Appointments\CalendarUserGetEventsFilter`
- `getProviderID(): ?string`
- `setProviderID(?string $providerID): Appointments\CalendarUserGetEventsFilter`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:66`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L66)

## Billing

### Billing\\Payments\\DeletePayment

`OpenEMR\Events\Billing\Payments\DeletePayment` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Billing/Payments/DeletePayment.php:15`](../../src/Events/Billing/Payments/DeletePayment.php#L15)

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTION_DELETE_PAYMENT` | `billing.payment.action.delete.payment` | [`interface/billing/search_payments.php:63`](../../interface/billing/search_payments.php#L63) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(int $paymentId)`
- `getPaymentId(): int`

</details>

### Billing\\Payments\\PostFrontPayment

`OpenEMR\Events\Billing\Payments\PostFrontPayment` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Billing/Payments/PostFrontPayment.php:15`](../../src/Events/Billing/Payments/PostFrontPayment.php#L15)

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTION_POST_FRONT_PAYMENT` | `billing.payment.action.post.front.payment` | [`interface/patient_file/front_payment.php:2014`](../../interface/patient_file/front_payment.php#L2014) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct()`

</details>

## CDA

### CDA\\CDAPostParseEvent

`OpenEMR\Events\CDA\CDAPostParseEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/CDA/CDAPostParseEvent.php:24`](../../src/Events/CDA/CDAPostParseEvent.php#L24)

> This event is dispatched when the CDA document is parsed. It is dispatched once for each component in the list of components and occurs after the core processing has occurred. It can return the manipulated templateData.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `cda.component.post.parse` | [`src/Services/Cda/CdaTemplateParse.php:105`](../../src/Services/Cda/CdaTemplateParse.php#L105) `Services\Cda\CdaTemplateParse::parseCDAEntryComponents`<br>[`src/Services/Cda/CdaTemplateParse.php:118`](../../src/Services/Cda/CdaTemplateParse.php#L118) `Services\Cda\CdaTemplateParse::parseCDAEntryComponents` |

<details><summary>Listener API</summary>

- `__construct(string $componentName, string $oid, array $component, array $templateData)`
- `getComponentName(): string`
- `getComponent(): array`
- `getTemplateData(): array`
- `getOid(): string`
- `setComponentName(string $componentName): void`
- `setComponent(array $component): void`
- `setTemplateData($templateData): void`
- `setOid(string $oid): void` — Set the OID

</details>

### CDA\\CDAPreParseEvent

`OpenEMR\Events\CDA\CDAPreParseEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/CDA/CDAPreParseEvent.php:24`](../../src/Events/CDA/CDAPreParseEvent.php#L24)

> This event is dispatched when the CDA document is parsed. It is dispatched prior to any processing of the data. It accepts the component data and returns data in the same shape as the component data

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `cda.component.pre.parse` | [`src/Services/Cda/CdaTemplateParse.php:96`](../../src/Services/Cda/CdaTemplateParse.php#L96) `Services\Cda\CdaTemplateParse::parseCDAEntryComponents` |

<details><summary>Listener API</summary>

- `__construct(array $components = [])`
- `getComponents(): array`
- `setComponents(array $components): void`

</details>

## Codes

### Codes\\CodeImportEvent

`OpenEMR\Events\Codes\CodeImportEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Codes/CodeImportEvent.php:28`](../../src/Events/Codes/CodeImportEvent.php#L28)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `code_types.import` | [`src/Controllers/Interface/Super/LoadCodesController.php:144`](../../src/Controllers/Interface/Super/LoadCodesController.php#L144) `Controllers\Interface\Super\LoadCodesController::handleUpload` |

Other constants: `MESSAGE_TYPE_SUCCESS` = `success`, `MESSAGE_TYPE_ERROR` = `error`, `PRIORITY_CORE_FALLBACK` = `-100`

<details><summary>Listener API</summary>

- `__construct(string $codeType, string $filePath, bool $isReplace)`
- `getCodeType(): string`
- `getFilePath(): string`
- `isReplace(): bool`
- `setHandled(bool $handled): void` — Claim (or un-claim) the import. Claiming stops propagation so no other listener runs.
- `isHandled(): bool`
- `addMessage(string $type, string $message): void`
- `getMessages(?string $type = ''): array`

</details>

Core listeners: `EVENT_NAME` → [`src/Controllers/Interface/Super/LoadCodesController.php:86`](../../src/Controllers/Interface/Super/LoadCodesController.php#L86)

### Codes\\CodeImportSupportedTypeFilterEvent

`OpenEMR\Events\Codes\CodeImportSupportedTypeFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Codes/CodeImportSupportedTypeFilterEvent.php:25`](../../src/Events/Codes/CodeImportSupportedTypeFilterEvent.php#L25)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `code_import_types.filter` | [`src/Controllers/Interface/Super/LoadCodesController.php:93`](../../src/Controllers/Interface/Super/LoadCodesController.php#L93) `Controllers\Interface\Super\LoadCodesController::dispatchAction` |

<details><summary>Listener API</summary>

- `__construct(array $supportedCodes = [])`
- `getSupportedCodeTypes(): array`
- `addSupportedCodeType(string $codeType): void`
- `removeSupportedCodeType(string $codeType): void`

</details>

### Codes\\CodeTypeInstalledEvent

`OpenEMR\Events\Codes\CodeTypeInstalledEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Codes/CodeTypeInstalledEvent.php:20`](../../src/Events/Codes/CodeTypeInstalledEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_INSTALLED_PRE` | `external_codes.installed.pre` | [`library/standard_tables_capture.inc.php:93`](../../library/standard_tables_capture.inc.php#L93) `rxnorm_import()`<br>[`library/standard_tables_capture.inc.php:335`](../../library/standard_tables_capture.inc.php#L335) `snomedRF2_import()`<br>[`library/standard_tables_capture.inc.php:522`](../../library/standard_tables_capture.inc.php#L522) `icd_import()`<br>[`library/standard_tables_capture.inc.php:636`](../../library/standard_tables_capture.inc.php#L636) `valueset_import()` |
| `EVENT_INSTALLED_POST` | `external_codes.installed.post` | [`library/standard_tables_capture.inc.php:164`](../../library/standard_tables_capture.inc.php#L164) `rxnorm_import()`<br>[`library/standard_tables_capture.inc.php:177`](../../library/standard_tables_capture.inc.php#L177) `snomed_import()`<br>[`library/standard_tables_capture.inc.php:278`](../../library/standard_tables_capture.inc.php#L278) `snomed_import()`<br>[`library/standard_tables_capture.inc.php:481`](../../library/standard_tables_capture.inc.php#L481) `snomedRF2_import()`<br>[`library/standard_tables_capture.inc.php:624`](../../library/standard_tables_capture.inc.php#L624) `icd_import()`<br>[`library/standard_tables_capture.inc.php:709`](../../library/standard_tables_capture.inc.php#L709) `valueset_import()` |

<details><summary>Listener API</summary>

- `__construct(string $code_type, array $details)`
- `getCodeType(): string`
- `setCodeType(string $code_type): Codes\CodeTypeInstalledEvent`
- `getDetails(): array`
- `setDetails(array $details): Codes\CodeTypeInstalledEvent`

</details>

Core listeners: `EVENT_INSTALLED_POST` → [`src/Services/CodeTypes/Subscriber/CodeTypeEventsSubscriber.php:90`](../../src/Services/CodeTypes/Subscriber/CodeTypeEventsSubscriber.php#L90)

### Codes\\ExternalCodesCreatedEvent

`OpenEMR\Events\Codes\ExternalCodesCreatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Codes/ExternalCodesCreatedEvent.php:17`](../../src/Events/Codes/ExternalCodesCreatedEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `external_codes.register` | [`custom/code_types.inc.php:244`](../../custom/code_types.inc.php#L244) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($externalCodeData)`
- `getExternalCodeData()`
- `setExternalCodeData($externalCodeData): void`

</details>

## Command

### Command\\CommandRunnerFilterEvent

`OpenEMR\Events\Command\CommandRunnerFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Command/CommandRunnerFilterEvent.php:22`](../../src/Events/Command/CommandRunnerFilterEvent.php#L22)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `openemr.command-runner.filter` | [`src/Common/Command/SymfonyCommandRunner.php:92`](../../src/Common/Command/SymfonyCommandRunner.php#L92) `Common\Command\SymfonyCommandRunner::findCommands` |

<details><summary>Listener API</summary>

- `__construct()`
- `getCommands(): array`
- `setCommand($fqdn, \Symfony\Component\Console\Command\Command $command)`
- `hasCommand($fqdn): bool`
- `removeCommand($command)`

</details>

## Core

### Core\\ModuleLoadEvents

`OpenEMR\Events\Core\ModuleLoadEvents` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Core/ModuleLoadEvents.php:17`](../../src/Events/Core/ModuleLoadEvents.php#L17)

**Note:** Fired once, after every enabled custom module's `openemr.bootstrap.php` has run. Carries the loaded and the failed module lists.

| Constant | Name | Dispatched in |
|---|---|---|
| `MODULES_LOADED` | `modules.loaded` | [`src/Core/ModulesApplication.php:182`](../../src/Core/ModulesApplication.php#L182) `Core\ModulesApplication::bootstrapCustomModules` |

<details><summary>Listener API</summary>

- `__construct($modules, $bootstrapFailures = [])`
- `getModulesLoadStatus(): array`

</details>

### Core\\SQLUpgradeEvent

`OpenEMR\Events\Core\SQLUpgradeEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Core/SQLUpgradeEvent.php:21`](../../src/Events/Core/SQLUpgradeEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_UPGRADE_PRE` | `core.upgrade.sql.pre` | [`src/Services/Utils/SQLUpgradeService.php:229`](../../src/Services/Utils/SQLUpgradeService.php#L229) `Services\Utils\SQLUpgradeService::upgradeFromSqlFile` |
| `EVENT_UPGRADE_POST` | `core.upgrade.sql.post` | [`src/Services/Utils/SQLUpgradeService.php:861`](../../src/Services/Utils/SQLUpgradeService.php#L861) `Services\Utils\SQLUpgradeService::upgradeFromSqlFile` |

<details><summary>Listener API</summary>

- `__construct($filename, $path, Services\Utils\Interfaces\ISQLUpgradeService $sqlUpgradeService)`
- `getFilename(): string`
- `setFilename(string $filename): Core\SQLUpgradeEvent`
- `getPath(): string`
- `setPath(string $path): Core\SQLUpgradeEvent`
- `getSqlUpgradeService(): Services\Utils\Interfaces\ISQLUpgradeService`
- `setSqlUpgradeService(Services\Utils\Interfaces\ISQLUpgradeService $sqlUpgradeService): Core\SQLUpgradeEvent`

</details>

Core listeners: `EVENT_UPGRADE_POST` → [`src/Services/CodeTypes/Subscriber/CodeTypeEventsSubscriber.php:90`](../../src/Services/CodeTypes/Subscriber/CodeTypeEventsSubscriber.php#L90)

### Core\\Sanitize\\IsAcceptedFileFilterEvent

`OpenEMR\Events\Core\Sanitize\IsAcceptedFileFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Core/Sanitize/IsAcceptedFileFilterEvent.php:20`](../../src/Events/Core/Sanitize/IsAcceptedFileFilterEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_GET_ACCEPTED_LIST` | `sanitize.isWhiteFile.getAcceptedList` | [`library/sanitize.inc.php:134`](../../library/sanitize.inc.php#L134) `isWhiteFile()` |
| `EVENT_FILTER_IS_ACCEPTED_FILE` | `sanitize.isWhiteFile.filterIsAccepted` | [`library/sanitize.inc.php:153`](../../library/sanitize.inc.php#L153) `isWhiteFile()` |

<details><summary>Listener API</summary>

- `__construct($file = null, $acceptedList = [])`
- `getAcceptedList(): array`
- `setAcceptedList(array $acceptedList): Core\Sanitize\IsAcceptedFileFilterEvent`
- `getFile(): string`
- `setFile(string $file): Core\Sanitize\IsAcceptedFileFilterEvent`
- `isAllowedFile(): bool`
- `setAllowedFile(bool $allowedFile): Core\Sanitize\IsAcceptedFileFilterEvent`
- `getMimeType(): string`
- `setMimeType(string $mimeType): Core\Sanitize\IsAcceptedFileFilterEvent`

</details>

Core listeners: `EVENT_FILTER_IS_ACCEPTED_FILE` → [`src/Common/DirectMessaging/LegacyPhiMailDocumentStore.php:67`](../../src/Common/DirectMessaging/LegacyPhiMailDocumentStore.php#L67)

### Core\\ScriptFilterEvent

`OpenEMR\Events\Core\ScriptFilterEvent` — extends `Core\TemplatePageEvent` — [`src/Events/Core/ScriptFilterEvent.php:19`](../../src/Events/Core/ScriptFilterEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `html.head.script.filter` | [`interface/main/calendar/modules/PostCalendar/pnadmin.php:487`](../../interface/main/calendar/modules/PostCalendar/pnadmin.php#L487) `postcalendar_admin_categories()`<br>[`interface/main/calendar/modules/PostCalendar/pnuserapi.php:516`](../../interface/main/calendar/modules/PostCalendar/pnuserapi.php#L516) `postcalendar_userapi_buildView()`<br>[`src/Core/Header.php:104`](../../src/Core/Header.php#L104) `Core\Header::setupHeader` |

<details><summary>Listener API</summary>

- `__construct(string $pageName)`
- `getScripts(): array`
- `setScripts(array $scripts): Core\ScriptFilterEvent`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:67`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L67)

### Core\\StyleFilterEvent

`OpenEMR\Events\Core\StyleFilterEvent` — extends `Core\TemplatePageEvent` — [`src/Events/Core/StyleFilterEvent.php:19`](../../src/Events/Core/StyleFilterEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `html.head.style.filter` | [`interface/main/calendar/modules/PostCalendar/pnadmin.php:491`](../../interface/main/calendar/modules/PostCalendar/pnadmin.php#L491) `postcalendar_admin_categories()`<br>[`interface/main/calendar/modules/PostCalendar/pnuserapi.php:520`](../../interface/main/calendar/modules/PostCalendar/pnuserapi.php#L520) `postcalendar_userapi_buildView()`<br>[`src/Core/Header.php:108`](../../src/Core/Header.php#L108) `Core\Header::setupHeader` |

<details><summary>Listener API</summary>

- `__construct(string $pageName)`
- `getStyles(): array`
- `setStyles(array $styles): Core\StyleFilterEvent`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php:68`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthCalendarController.php#L68)

### Core\\TemplatePageEvent

`OpenEMR\Events\Core\TemplatePageEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Core/TemplatePageEvent.php:24`](../../src/Events/Core/TemplatePageEvent.php#L24)

**Note:** The SMART/OAuth controllers dispatch it with no name argument, so there its event name is the class name, `OpenEMR\Events\Core\TemplatePageEvent`. The other sites use `RENDER_EVENT`. Listeners can swap the Twig template and change its variables before core renders it.

| Constant | Name | Dispatched in |
|---|---|---|
| `RENDER_EVENT` | `events.core.page` | [`interface/forms/clinical_notes/new.php:142`](../../interface/forms/clinical_notes/new.php#L142) `(file scope)`<br>[`interface/forms/newpatient/C_EncounterVisitForm.class.php:748`](../../interface/forms/newpatient/C_EncounterVisitForm.class.php#L748) `Forms\NewPatient\C_EncounterVisitForm::render`<br>[`interface/login/login.php:272`](../../interface/login/login.php#L272) `(file scope)`<br>[`interface/main/about_page.php:60`](../../interface/main/about_page.php#L60) `(file scope)` |
| — | `(class name)` | [`src/FHIR/SMART/ClientAdminController.php:281`](../../src/FHIR/SMART/ClientAdminController.php#L281) `FHIR\SMART\ClientAdminController::renderTwigPage`<br>[`src/RestControllers/AuthorizationController.php:1260`](../../src/RestControllers/AuthorizationController.php#L1260) `RestControllers\AuthorizationController::renderTwigPage`<br>[`src/RestControllers/SMART/SMARTAuthorizationController.php:331`](../../src/RestControllers/SMART/SMARTAuthorizationController.php#L331) `RestControllers\SMART\SMARTAuthorizationController::renderTwigPage`<br>[`src/RestControllers/SMART/SMARTAuthorizationController.php:356`](../../src/RestControllers/SMART/SMARTAuthorizationController.php#L356) `RestControllers\SMART\SMARTAuthorizationController::renderTwigJson` |

Other constants: `CONTEXT_ARGUMENT_SCRIPT_NAME` = `script_name`

<details><summary>Listener API</summary>

- `__construct(string $pageName, $context = [], string $twigTemplate = "", $twigVariables = [])`
- `getContext(): array`
- `setContext(array $context): Core\TemplatePageEvent`
- `getContextArgument($key)`
- `setContextArgument(string $key, $value)` — Sets the context argument
- `getTwigVariables(): array` — Get the array of twig variables to render to a page
- `setTwigVariables(array $variables)` — Set the twig variables array.
- `emptyTwigVariables(): void`
- `setTwigTemplate(string $template): self`
- `getTwigTemplate(): string`
- `getPageName(): string`
- `setPageName(string $pageName): Core\TemplatePageEvent`

</details>

### Core\\TwigEnvironmentEvent

`OpenEMR\Events\Core\TwigEnvironmentEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Core/TwigEnvironmentEvent.php:33`](../../src/Events/Core/TwigEnvironmentEvent.php#L33)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_CREATED` | `core.twig.environment.create` | [`src/Common/Twig/TwigContainer.php:90`](../../src/Common/Twig/TwigContainer.php#L90) `Common\Twig\TwigContainer::getTwig` |

<details><summary>Listener API</summary>

- `__construct(\Twig\Environment $environment)`
- `getTwigEnvironment(): \Twig\Environment`

</details>

In-tree module examples: `EVENT_CREATED` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php:212`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php#L212)

## Core (root)

### AbstractBoundFilterEvent

`OpenEMR\Events\AbstractBoundFilterEvent` (abstract) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/AbstractBoundFilterEvent.php:21`](../../src/Events/AbstractBoundFilterEvent.php#L21)

> Event object template for creating bound filter events

**Note:** Base class for the SQL filter events (`AppointmentsFilterEvent`, `PatientFinderFilterEvent`, `PatientSelectFilterEvent`). A listener adds a WHERE fragment and its bound values to the `BoundFilter`; core ANDs it into the query. Always use `?` placeholders.

<details><summary>Listener API</summary>

- `__construct(BoundFilter $boundFilter)`
- `getBoundFilter(): BoundFilter`
- `setBoundFilter(BoundFilter $boundFilter)`

</details>

## Encounter

### Encounter\\EncounterButtonEvent

`OpenEMR\Events\Encounter\EncounterButtonEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Encounter/EncounterButtonEvent.php:15`](../../src/Events/Encounter/EncounterButtonEvent.php#L15)

**Note:** Nothing in the tree dispatches it. Don't build on it; use `EncounterMenuEvent` instead.

| Constant | Name | Dispatched in |
|---|---|---|
| `BUTTON_RENDER` | `button.render` | _not dispatched by core_ |

<details><summary>Listener API</summary>

- `setButton($button): void`
- `displayButton()`

</details>

### Encounter\\EncounterFormsListRenderEvent

`OpenEMR\Events\Encounter\EncounterFormsListRenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Encounter/EncounterFormsListRenderEvent.php:18`](../../src/Events/Encounter/EncounterFormsListRenderEvent.php#L18)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_SECTION_RENDER_PRE` | `forms.encounter.list.render.pre` | [`interface/patient_file/encounter/forms.php:731`](../../interface/patient_file/encounter/forms.php#L731) `(file scope)` |
| `EVENT_SECTION_RENDER_POST` | `forms.encounter.list.render.post` | [`interface/patient_file/encounter/forms.php:1103`](../../interface/patient_file/encounter/forms.php#L1103) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(?int $encounter = null, string $attendantType = 'pid', ?int $pid = null, ?int $groupId = null)`
- `getAttendantType(): string`
- `setAttendantType(string $attendantType): void`
- `setGroupId(?int $groupId): void`
- `getGroupId()`
- `getPid(): ?int`
- `setPid(?int $pid): Encounter\EncounterFormsListRenderEvent`
- `getEncounter(): ?int`
- `setEncounter(?int $encounter): Encounter\EncounterFormsListRenderEvent`

</details>

### Encounter\\EncounterMenuEvent

`OpenEMR\Events\Encounter\EncounterMenuEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Encounter/EncounterMenuEvent.php:20`](../../src/Events/Encounter/EncounterMenuEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `MENU_RENDER` | `menu.render` | [`interface/patient_file/encounter/forms.php:707`](../../interface/patient_file/encounter/forms.php#L707) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(array $menu = [])`
- `getMenuData(): array`
- `setMenuData(array $menu): void`

</details>

Core listeners: `MENU_RENDER` → [`interface/patient_file/encounter/forms.php:607`](../../interface/patient_file/encounter/forms.php#L607); `MENU_RENDER` → [`interface/patient_file/encounter/forms.php:656`](../../interface/patient_file/encounter/forms.php#L656)

### Encounter\\LoadEncounterFormFilterEvent

`OpenEMR\Events\Encounter\LoadEncounterFormFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Encounter/LoadEncounterFormFilterEvent.php:20`](../../src/Events/Encounter/LoadEncounterFormFilterEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `encounter.load_form_filter` | [`src/Common/Forms/FormLocator.php:68`](../../src/Common/Forms/FormLocator.php#L68) `Common\Forms\FormLocator::locateFile` |

<details><summary>Listener API</summary>

- `__construct(string $formname, string $dir, string $pageName)`
- `getFormName()`
- `getPageName(): string`
- `getPid(): ?int`
- `setPid(?int $pid): void`
- `getDir(): string`
- `getEncounter(): ?int`
- `setEncounter(?int $encounter): void`
- `setFormName(string $formName): void` — Will die if form name is invalid characters
- `setPageName(string $pageName): void`
- `setDir(string $dir): void`
- `getFormIncludePath(): string`
- `setIsLayoutBasedForm(bool $isLBF)`
- `isLayoutBasedForm(): bool`

</details>

## Facility

### Facility\\FacilityCreatedEvent

`OpenEMR\Events\Facility\FacilityCreatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Facility/FacilityCreatedEvent.php:17`](../../src/Events/Facility/FacilityCreatedEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `facility.created` | [`src/Services/FacilityService.php:469`](../../src/Services/FacilityService.php#L469) `Services\FacilityService::insertFacility` |

<details><summary>Listener API</summary>

- `__construct($facilityData)`
- `getFacilityData()`
- `setFacilityData($facilityData): void`

</details>

### Facility\\FacilityUpdatedEvent

`OpenEMR\Events\Facility\FacilityUpdatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Facility/FacilityUpdatedEvent.php:17`](../../src/Events/Facility/FacilityUpdatedEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `facility.updated` | [`src/Services/FacilityService.php:428`](../../src/Services/FacilityService.php#L428) `Services\FacilityService::updateFacilityAndUsers` |

<details><summary>Listener API</summary>

- `__construct($dataBeforeUpdate, $newFacilityData)`
- `getDataBeforeUpdate()`
- `setDataBeforeUpdate($dataBeforeUpdate): void`
- `getNewFacilityData()`
- `setNewFacilityData($newFacilityData): void`

</details>

## Globals

### Globals\\GlobalsInitializedEvent

`OpenEMR\Events\Globals\GlobalsInitializedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Globals/GlobalsInitializedEvent.php:23`](../../src/Events/Globals/GlobalsInitializedEvent.php#L23)

> Event object for creating custom global settings

**Note:** Fired when the globals metadata (the Admin > Config sections and fields) is built. Modules use it to add their own settings section; see the weno, telehealth and ehi-exporter modules.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `globals.initialized` | [`library/globals.inc.php:4687`](../../library/globals.inc.php#L4687) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(Services\Globals\GlobalsService $globalsService)`
- `getGlobalsService()`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php:256`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php#L256); `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-ehi-exporter/src/Bootstrap.php:163`](../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Bootstrap.php#L163); `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:227`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L227); `EVENT_HANDLE` → [`interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php:41`](../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php#L41)

## Main

### Main\\Tabs\\RenderEvent

`OpenEMR\Events\Main\Tabs\RenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Main/Tabs/RenderEvent.php:18`](../../src/Events/Main/Tabs/RenderEvent.php#L18)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_BODY_RENDER_PRE` | `main.body.render.pre` | [`interface/main/tabs/main.php:737`](../../interface/main/tabs/main.php#L737) `(file scope)` |
| `EVENT_BODY_RENDER_NAV` | `main.body.render.nav` | [`interface/main/tabs/main.php:796`](../../interface/main/tabs/main.php#L796) `(file scope)` |
| `EVENT_BODY_RENDER_POST` | `main.body.render.post` | [`interface/main/tabs/main.php:844`](../../interface/main/tabs/main.php#L844) `(file scope)` |

In-tree module examples: `EVENT_BODY_RENDER_NAV` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:83`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L83); `EVENT_BODY_RENDER_POST` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php:213`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Bootstrap.php#L213); `EVENT_BODY_RENDER_POST` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:84`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L84)

## Menu

### Menu\\MenuEvent

`OpenEMR\Menu\MenuEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Menu/MenuEvent.php:17`](../../src/Menu/MenuEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `MENU_UPDATE` | `menu.update` | [`src/Menu/MainMenuRole.php:72`](../../src/Menu/MainMenuRole.php#L72) `Menu\MainMenuRole::getMenu` |
| `MENU_RESTRICT` | `menu.restrict` | [`src/Menu/MainMenuRole.php:77`](../../src/Menu/MainMenuRole.php#L77) `Menu\MainMenuRole::getMenu` |

<details><summary>Listener API</summary>

- `__construct($menu = [])`
- `getMenu()` — Get a list of menu items
- `setMenu(array $menu)`

</details>

In-tree module examples: `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php:64`](../../interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php#L64); `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-ehi-exporter/src/Bootstrap.php:116`](../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Bootstrap.php#L116); `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:249`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L249); `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-prior-authorizations/openemr.bootstrap.php:83`](../../interface/modules/custom_modules/oe-module-prior-authorizations/openemr.bootstrap.php#L83); `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:235`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L235); `MENU_UPDATE` → [`interface/modules/zend_modules/module/Application/src/Application/Listener/ModuleMenuSubscriber.php:39`](../../interface/modules/zend_modules/module/Application/src/Application/Listener/ModuleMenuSubscriber.php#L39); …

### Menu\\PatientMenuEvent

`OpenEMR\Menu\PatientMenuEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Menu/PatientMenuEvent.php:19`](../../src/Menu/PatientMenuEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `MENU_UPDATE` | `patient.menu.update` | [`src/Menu/PatientMenuRole.php:83`](../../src/Menu/PatientMenuRole.php#L83) `Menu\PatientMenuRole::getMenu` |
| `MENU_RESTRICT` | `patient.menu.restrict` | [`src/Menu/PatientMenuRole.php:88`](../../src/Menu/PatientMenuRole.php#L88) `Menu\PatientMenuRole::getMenu` |

<details><summary>Listener API</summary>

- `__construct($menu = [])`
- `getMenu()` — Get a list of menu items
- `setMenu(array $menu)`

</details>

In-tree module examples: `MENU_UPDATE` → [`interface/modules/custom_modules/oe-module-prior-authorizations/openemr.bootstrap.php:84`](../../interface/modules/custom_modules/oe-module-prior-authorizations/openemr.bootstrap.php#L84)

## Messaging

### Messaging\\FaxAttachmentViewEvent

`OpenEMR\Events\Messaging\FaxAttachmentViewEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Messaging/FaxAttachmentViewEvent.php:24`](../../src/Events/Messaging/FaxAttachmentViewEvent.php#L24)

> The message inbox posts the supplied fields plus `docid` to the viewer URL and shows the `base64` and `mime` members of the JSON reply. With no viewer set, core shows the attachment's title without a link.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `messages.fax_attachment.view` | [`interface/main/messages/templates/linked_documents.php:64`](../../interface/main/messages/templates/linked_documents.php#L64) `(file scope)` |

<details><summary>Listener API</summary>

- `setViewer(string $url, array $fields): void`
- `getViewerUrl(): ?string`
- `getViewerFields(): array`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-faxsms/src/BootstrapService.php:62`](../../interface/modules/custom_modules/oe-module-faxsms/src/BootstrapService.php#L62)

### Messaging\\SendNotificationEvent

`OpenEMR\Events\Messaging\SendNotificationEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Messaging/SendNotificationEvent.php:31`](../../src/Events/Messaging/SendNotificationEvent.php#L31)

**Note:** The fax/SMS module listens for `SEND_NOTIFICATION_BY_SERVICE` (`sendNotification.send`), but nothing in the tree dispatches it, and the two `*_UNIVERSAL` render names have no dispatcher either. A module that wants to trigger a send dispatches `SEND_NOTIFICATION_BY_SERVICE` itself.

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTIONS_RENDER_NOTIFICATION_POST` | `sendNotification.actions.render.post` | [`interface/modules/custom_modules/oe-module-faxsms/messageUI.php:192`](../../interface/modules/custom_modules/oe-module-faxsms/messageUI.php#L192) `(file scope)`<br>[`portal/import_template_ui.php:1024`](../../portal/import_template_ui.php#L1024) `(file scope)` |
| `JAVASCRIPT_READY_NOTIFICATION_POST` | `sendNotification.javascript.load.post` | [`interface/modules/custom_modules/oe-module-faxsms/messageUI.php:107`](../../interface/modules/custom_modules/oe-module-faxsms/messageUI.php#L107) `(file scope)`<br>[`portal/import_template_ui.php:109`](../../portal/import_template_ui.php#L109) `(file scope)` |
| `SEND_NOTIFICATION_BY_SERVICE` | `sendNotification.send` | _not dispatched by core_ |
| `SEND_NOTIFICATION_SERVICE_ONETIME` | `sendNotification.service.onetime` | [`src/Services/PatientPortalService.php:101`](../../src/Services/PatientPortalService.php#L101) `Services\PatientPortalService::dispatchPortalOneTimeDocumentRequest` |
| `ACTIONS_RENDER_NOTIFICATION_UNIVERSAL` | `sendNotification.actions.render.universal` | _not dispatched by core_ |
| `JAVASCRIPT_LOAD_NOTIFICATION_UNIVERSAL` | `sendNotification.javascript.load.universal` | _not dispatched by core_ |
| `SEND_NOTIFICATION_SERVICE_UNIVERSAL_ONETIME` | `sendNotification.service.universal.onetime` | [`interface/modules/custom_modules/oe-module-faxsms/library/api_onetime.php:75`](../../interface/modules/custom_modules/oe-module-faxsms/library/api_onetime.php#L75) `doOnetimeInvoiceRequest()` |

<details><summary>Listener API</summary>

- `__construct($pid, $data = [], $sendMethod = 'both')`
- `setSendNotificationMethod(string $sendNotificationMethod): void`
- `setPatientDetails($pid): void`
- `getPatientDetails(): bool|array`
- `getSendNotificationMethod(): string`
- `fetchPatientDetails($id): bool|array`
- `getEventData()`
- `setEventData($data)`
- `getEncodedPatientDetails()`
- `getPid(): string`
- `verifyAcl(string $sect = 'patients', string $v = 'docs', string $u = ''): bool`

</details>

In-tree module examples: `ACTIONS_RENDER_NOTIFICATION_POST` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:80`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L80); `JAVASCRIPT_READY_NOTIFICATION_POST` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:81`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L81); `SEND_NOTIFICATION_BY_SERVICE` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:66`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L66); `SEND_NOTIFICATION_SERVICE_ONETIME` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:66`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L66); `SEND_NOTIFICATION_SERVICE_UNIVERSAL_ONETIME` → [`interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php:66`](../../interface/modules/custom_modules/oe-module-faxsms/src/Events/NotificationEventListener.php#L66)

### Messaging\\SendSmsEvent

`OpenEMR\Events\Messaging\SendSmsEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Messaging/SendSmsEvent.php:28`](../../src/Events/Messaging/SendSmsEvent.php#L28)

> Class SendSmsEvent

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTIONS_RENDER_SMS_POST` | `sendSMS.actions.render.post` | [`portal/messaging/messages.php:203`](../../portal/messaging/messages.php#L203) `(file scope)` |
| `JAVASCRIPT_READY_SMS_POST` | `sendSMS.javascript.load.post` | [`portal/messaging/messages.php:160`](../../portal/messaging/messages.php#L160) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid)`
- `getPid(): string`
- `fetchPatientPhone($id): bool|array|string`
- `getRecipientPhone(): string`
- `verifyAcl($sect = 'patients', $v = 'docs', $u = ''): bool`

</details>

In-tree module examples: `ACTIONS_RENDER_SMS_POST` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:352`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L352); `JAVASCRIPT_READY_SMS_POST` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:353`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L353)

### Messaging\\ServiceInboxEvent

`OpenEMR\Events\Messaging\ServiceInboxEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Messaging/ServiceInboxEvent.php:25`](../../src/Events/Messaging/ServiceInboxEvent.php#L25)

> Core shows the Pending Faxes and Pending SMS entries only for the inboxes a listener supplies, so a disabled or missing messaging module leaves no link. The menu also hides while its pending counts are zero, and only the Fax/SMS module reports counts so far (#15912), so another module's inbox stays hidden.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `messaging.service_inbox` | [`interface/main/tabs/main.php:74`](../../interface/main/tabs/main.php#L74) `(file scope)` |

<details><summary>Listener API</summary>

- `setFaxInboxUrl(string $url): void`
- `setSmsInboxUrl(string $url): void`
- `getFaxInboxUrl(): ?string`
- `getSmsInboxUrl(): ?string`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-faxsms/src/BootstrapService.php:48`](../../interface/modules/custom_modules/oe-module-faxsms/src/BootstrapService.php#L48)

## Patient

### Patient\\BeforePatientCreatedEvent

`OpenEMR\Events\Patient\BeforePatientCreatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/BeforePatientCreatedEvent.php:21`](../../src/Events/Patient/BeforePatientCreatedEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.before-created` | [`src/Services/PatientService.php:190`](../../src/Services/PatientService.php#L190) `Services\PatientService::databaseInsert` |

<details><summary>Listener API</summary>

- `__construct(array $patientData)`
- `getPatientData()`
- `setPatientData(array $patientData): void`

</details>

### Patient\\BeforePatientUpdatedEvent

`OpenEMR\Events\Patient\BeforePatientUpdatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/BeforePatientUpdatedEvent.php:21`](../../src/Events/Patient/BeforePatientUpdatedEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.before-updated` | [`src/Services/PatientService.php:270`](../../src/Services/PatientService.php#L270) `Services\PatientService::databaseUpdate` |

<details><summary>Listener API</summary>

- `__construct(array $patientData)`
- `getPatientData(): array`
- `setPatientData(array $patientData): void`

</details>

### Patient\\DuplicatePatientReportColumnsEvent

`OpenEMR\Events\Patient\DuplicatePatientReportColumnsEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/DuplicatePatientReportColumnsEvent.php:54`](../../src/Events/Patient/DuplicatePatientReportColumnsEvent.php#L54)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `duplicate_patient_report_columns.filter` | [`src/Controllers/Interface/PatientFile/ManageDuplicatePatientsController.php:191`](../../src/Controllers/Interface/PatientFile/ManageDuplicatePatientsController.php#L191) `Controllers\Interface\PatientFile\ManageDuplicatePatientsController::resolveColumns` |

<details><summary>Listener API</summary>

- `__construct(array $columns = [])`
- `getColumns(): array`
- `setColumns(array $columns): void`
- `add(Services\Patient\DuplicatePatientColumn $column): void` — Append a column, replacing any existing column with the same key.
- `insertAfter(string $key, Services\Patient\DuplicatePatientColumn $column): void` — Place a column directly after the named one, or at the end when that key is not present.
- `remove(string $key): void`
- `has(string $key): bool`

</details>

### Patient\\PatientBeforeCreatedAuxEvent

`OpenEMR\Events\Patient\PatientBeforeCreatedAuxEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/PatientBeforeCreatedAuxEvent.php:25`](../../src/Events/Patient/PatientBeforeCreatedAuxEvent.php#L25)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.before-created-aux` | [`interface/new/new_comprehensive_save.php:119`](../../interface/new/new_comprehensive_save.php#L119) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid, array $patientData)`
- `getPatientData()`
- `setPatientData($pid, array $patientData): void`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:369`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L369)

### Patient\\PatientCreatedEvent

`OpenEMR\Events\Patient\PatientCreatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/PatientCreatedEvent.php:21`](../../src/Events/Patient/PatientCreatedEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.created` | [`src/Events/Patient/PatientCreatedEventNotifier.php:51`](../../src/Events/Patient/PatientCreatedEventNotifier.php#L51) `Patient\PatientCreatedEventNotifier::notify`<br>[`src/Services/PatientService.php:202`](../../src/Services/PatientService.php#L202) `Services\PatientService::databaseInsert` |

<details><summary>Listener API</summary>

- `__construct(array $patientData)`
- `getPatientData()`
- `setPatientData(array $patientData): void`

</details>

Core listeners: `EVENT_HANDLE` → [`src/Services/FHIR/Subscriber/UuidMappingEventsSubscriber.php:55`](../../src/Services/FHIR/Subscriber/UuidMappingEventsSubscriber.php#L55)

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php:54`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php#L54)

### Patient\\PatientUpdatedEvent

`OpenEMR\Events\Patient\PatientUpdatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/PatientUpdatedEvent.php:21`](../../src/Events/Patient/PatientUpdatedEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.updated` | [`src/Services/PatientService.php:290`](../../src/Services/PatientService.php#L290) `Services\PatientService::databaseUpdate` |

<details><summary>Listener API</summary>

- `__construct($dataBeforeUpdate, $newPatientData)`
- `getDataBeforeUpdate()`
- `setDataBeforeUpdate($dataBeforeUpdate): void`
- `getNewPatientData()`
- `setNewPatientData($newPatientData): void`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php:55`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php#L55)

### Patient\\PatientUpdatedEventAux

`OpenEMR\Events\Patient\PatientUpdatedEventAux` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/PatientUpdatedEventAux.php:21`](../../src/Events/Patient/PatientUpdatedEventAux.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.updated.aux` | [`interface/patient_file/summary/demographics_save.php:441`](../../interface/patient_file/summary/demographics_save.php#L441) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid, $updatedPatientData)`
- `getUpdatedPatientData()`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:386`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L386)

### Patient\\Summary\\Card\\RenderEvent

`OpenEMR\Events\Patient\Summary\Card\RenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/Summary/Card/RenderEvent.php:18`](../../src/Events/Patient/Summary/Card/RenderEvent.php#L18)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientSummaryCard.render` | [`interface/patient_file/summary/demographics.php:1432`](../../interface/patient_file/summary/demographics.php#L1432) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1452`](../../interface/patient_file/summary/demographics.php#L1452) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1474`](../../interface/patient_file/summary/demographics.php#L1474) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1495`](../../interface/patient_file/summary/demographics.php#L1495) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1525`](../../interface/patient_file/summary/demographics.php#L1525) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1555`](../../interface/patient_file/summary/demographics.php#L1555) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1609`](../../interface/patient_file/summary/demographics.php#L1609) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1684`](../../interface/patient_file/summary/demographics.php#L1684) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1695`](../../interface/patient_file/summary/demographics.php#L1695) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1758`](../../interface/patient_file/summary/demographics.php#L1758) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1784`](../../interface/patient_file/summary/demographics.php#L1784) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1964`](../../interface/patient_file/summary/demographics.php#L1964) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:2053`](../../interface/patient_file/summary/demographics.php#L2053) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:2083`](../../interface/patient_file/summary/demographics.php#L2083) `(file scope)`<br>[`src/Patient/Cards/BillingViewCard.php:75`](../../src/Patient/Cards/BillingViewCard.php#L75) `Patient\Cards\BillingViewCard::setupBillingData`<br>[`src/Patient/Cards/CareExperiencePreferenceViewCard.php:98`](../../src/Patient/Cards/CareExperiencePreferenceViewCard.php#L98) `Patient\Cards\CareExperiencePreferenceViewCard::getTemplateVariables`<br>[`src/Patient/Cards/CareTeamViewCard.php:118`](../../src/Patient/Cards/CareTeamViewCard.php#L118) `Patient\Cards\CareTeamViewCard::getTemplateVariables`<br>[`src/Patient/Cards/DemographicsViewCard.php:59`](../../src/Patient/Cards/DemographicsViewCard.php#L59) `Patient\Cards\DemographicsViewCard::setupDemographicsData`<br>[`src/Patient/Cards/InsuranceViewCard.php:75`](../../src/Patient/Cards/InsuranceViewCard.php#L75) `Patient\Cards\InsuranceViewCard::getTemplateVariables`<br>[`src/Patient/Cards/PortalCard.php:59`](../../src/Patient/Cards/PortalCard.php#L59) `Patient\Cards\PortalCard::renderCard`<br>[`src/Patient/Cards/TreatmentPreferenceViewCard.php:98`](../../src/Patient/Cards/TreatmentPreferenceViewCard.php#L98) `Patient\Cards\TreatmentPreferenceViewCard::getTemplateVariables` |

<details><summary>Listener API</summary>

- `__construct(string $cardID)`
- `getCard(): string` — Get the name of the card
- `setCard(string $card): void` — Set the card ID
- `addAppendedData(Patient\Summary\Card\RenderInterface $object, $position = null): void` — Add content to the end of a card
- `addPrependedData(Patient\Summary\Card\RenderInterface $object, $position = null): void` — Add content to the beginning of a card
- `getAppendedInjection(): array` — Get the data to be appended data
- `getPrependedInjection(): array` — Get the data to be prepended data

</details>

### Patient\\Summary\\Card\\SectionEvent

`OpenEMR\Events\Patient\Summary\Card\SectionEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/Summary/Card/SectionEvent.php:22`](../../src/Events/Patient/Summary/Card/SectionEvent.php#L22)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `section.render` | [`interface/patient_file/summary/demographics.php:1386`](../../interface/patient_file/summary/demographics.php#L1386) `(file scope)`<br>[`interface/patient_file/summary/demographics.php:1642`](../../interface/patient_file/summary/demographics.php#L1642) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(string $section)`
- `getSection(): string` — Return the section name being rendered
- `getCards(): array` — Return an array of CardInterface objects
- `addCard(Patient\Summary\Card\CardInterface $card, ?int $position = null): void` — Add a new Card to the Card Array.

</details>

Core listeners: `EVENT_HANDLE` → [`src/Patient/Cards/PortalCard.php:104`](../../src/Patient/Cards/PortalCard.php#L104)

### Patient\\Summary\\PortalCredentialsTemplateDataFilterEvent

`OpenEMR\Events\Patient\Summary\PortalCredentialsTemplateDataFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/Summary/PortalCredentialsTemplateDataFilterEvent.php:18`](../../src/Events/Patient/Summary/PortalCredentialsTemplateDataFilterEvent.php#L18)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patient.portal-credentials.filter` | [`src/Services/PatientAccessOnsiteService.php:227`](../../src/Services/PatientAccessOnsiteService.php#L227) `Services\PatientAccessOnsiteService::filterTwigTemplateData` |

<details><summary>Listener API</summary>

- `__construct()`
- `getPid(): int`
- `setPid(int $pid): Patient\Summary\PortalCredentialsTemplateDataFilterEvent`
- `getTemplateName(): string`
- `setTemplateName(string $templateName): Patient\Summary\PortalCredentialsTemplateDataFilterEvent`
- `getData(): array`
- `setData(array $data): Patient\Summary\PortalCredentialsTemplateDataFilterEvent`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthPatientAdminController.php:40`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthPatientAdminController.php#L40)

### Patient\\Summary\\PortalCredentialsUpdatedEvent

`OpenEMR\Events\Patient\Summary\PortalCredentialsUpdatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Patient/Summary/PortalCredentialsUpdatedEvent.php:21`](../../src/Events/Patient/Summary/PortalCredentialsUpdatedEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_UPDATE_PRE` | `patient.portal-credentials.update.pre` | [`src/Services/PatientAccessOnsiteService.php:126`](../../src/Services/PatientAccessOnsiteService.php#L126) `Services\PatientAccessOnsiteService::saveCredentials` |
| `EVENT_UPDATE_POST` | `patient.portal-credentials.update.post` | [`src/Services/PatientAccessOnsiteService.php:160`](../../src/Services/PatientAccessOnsiteService.php#L160) `Services\PatientAccessOnsiteService::saveCredentials` |

<details><summary>Listener API</summary>

- `__construct(int $pid)`
- `getPid(): int`
- `setPid(int $pid): Patient\Summary\PortalCredentialsUpdatedEvent`
- `getUsername(): string`
- `setUsername(string $username): Patient\Summary\PortalCredentialsUpdatedEvent`
- `getLoginUsername(): string`
- `setLoginUsername(string $loginUsername): Patient\Summary\PortalCredentialsUpdatedEvent`

</details>

In-tree module examples: `EVENT_UPDATE_POST` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthPatientAdminController.php:42`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthPatientAdminController.php#L42)

## PatientDemographics

### PatientDemographics\\RenderEvent

`OpenEMR\Events\PatientDemographics\RenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDemographics/RenderEvent.php:23`](../../src/Events/PatientDemographics/RenderEvent.php#L23)

> Event object for restricting access to users viewing patients' demographics screen

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_SECTION_LIST_RENDER_TOP` | `patientDemographics.render.section.top` | [`interface/patient_file/summary/demographics.php:1096`](../../interface/patient_file/summary/demographics.php#L1096) `(file scope)` |
| `EVENT_SECTION_LIST_RENDER_BEFORE` | `patientDemographics.render.section.before` | [`interface/patient_file/summary/demographics.php:1401`](../../interface/patient_file/summary/demographics.php#L1401) `(file scope)` |
| `EVENT_SECTION_LIST_RENDER_AFTER` | `patientDemographics.render.section.after` | [`interface/patient_file/summary/demographics.php:1580`](../../interface/patient_file/summary/demographics.php#L1580) `(file scope)` |
| `EVENT_RENDER_POST_PAGELOAD` | `patientDemographics.render.post_page_load` | [`interface/patient_file/summary/demographics.php:2126`](../../interface/patient_file/summary/demographics.php#L2126) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid)`
- `getPid()`

</details>

Core listeners: `EVENT_SECTION_LIST_RENDER_AFTER` → [`src/FHIR/SMART/SmartLaunchController.php:62`](../../src/FHIR/SMART/SmartLaunchController.php#L62)

In-tree module examples: `EVENT_SECTION_LIST_RENDER_BEFORE` → [`interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php:56`](../../interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php#L56); `EVENT_SECTION_LIST_RENDER_BEFORE` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:173`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L173)

### PatientDemographics\\RenderPharmacySectionEvent

`OpenEMR\Events\PatientDemographics\RenderPharmacySectionEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDemographics/RenderPharmacySectionEvent.php:24`](../../src/Events/PatientDemographics/RenderPharmacySectionEvent.php#L24)

> Event object for know what type of appointment has been set on the calendar

**Note:** `RENDER_JAVASCRIPT` has no dispatcher anywhere in the tree.

| Constant | Name | Dispatched in |
|---|---|---|
| `RENDER_JAVASCRIPT` | `patientDemographics.render.javascript` | _not dispatched by core_ |
| `RENDER_AFTER_PHARMACY_SECTION` | `patientDemographics.render.section.after.pharmacy` | [`library/options.inc.php:892`](../../library/options.inc.php#L892) `generate_form_field()` |
| `RENDER_AFTER_SELECTED_PHARMACY_SECTION` | `patientDemographics.render.after.selected.pharmacy` | [`library/options.inc.php:2423`](../../library/options.inc.php#L2423) `generate_display_field()` |

<details><summary>Listener API</summary>

- `__construct()`

</details>

In-tree module examples: `RENDER_AFTER_PHARMACY_SECTION` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:330`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L330); `RENDER_AFTER_SELECTED_PHARMACY_SECTION` → [`interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php:352`](../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php#L352)

### PatientDemographics\\UpdateEvent

`OpenEMR\Events\PatientDemographics\UpdateEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDemographics/UpdateEvent.php:22`](../../src/Events/PatientDemographics/UpdateEvent.php#L22)

> Event object for restricting access to users updating patients

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientDemographics.update` | [`interface/patient_file/summary/demographics_full.php:65`](../../interface/patient_file/summary/demographics_full.php#L65) `(file scope)`<br>[`interface/patient_file/summary/insurance_edit.php:60`](../../interface/patient_file/summary/insurance_edit.php#L60) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid)`
- `getPid()`
- `authorized()`
- `setAuthorized($authorized)`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/zend_modules/module/PatientFilter/Module.php:79`](../../interface/modules/zend_modules/module/PatientFilter/Module.php#L79)

### PatientDemographics\\ViewEvent

`OpenEMR\Events\PatientDemographics\ViewEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDemographics/ViewEvent.php:22`](../../src/Events/PatientDemographics/ViewEvent.php#L22)

> Event object for restricting access to users viewing patients' demographics screen

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientDemographics.view` | [`interface/patient_file/summary/demographics.php:95`](../../interface/patient_file/summary/demographics.php#L95) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($pid)`
- `getPid()`
- `authorized()`
- `setAuthorized($authorized)`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/zend_modules/module/PatientFilter/Module.php:78`](../../interface/modules/zend_modules/module/PatientFilter/Module.php#L78)

## PatientDocuments

### PatientDocuments\\PatientDocumentCreateCCDAEvent

`OpenEMR\Events\PatientDocuments\PatientDocumentCreateCCDAEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientDocumentCreateCCDAEvent.php:19`](../../src/Events/PatientDocuments/PatientDocumentCreateCCDAEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME_CCDA_CREATE` | `patient.ccda.create` | [`src/Services/FHIR/FhirDocRefService.php:206`](../../src/Services/FHIR/FhirDocRefService.php#L206) `Services\FHIR\FhirDocRefService::getDocumentReferenceForCCDAEvent` |

<details><summary>Listener API</summary>

- `__construct($pid)`
- `getPid(): int`
- `setPid(int $pid): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `addComponent(string $component)`
- `getComponents(): array`
- `setComponents(array $components): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getFormat()`
- `setFormat($format)`
- `getRecipient(): string`
- `setRecipient(string $recipient): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getCcdaId(): ?int`
- `setCcdaId(int $ccdaId): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getFileUrl(): string`
- `setFileUrl(string $fileUrl): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getDateFrom(): ?\DateTime`
- `setDateFrom(?\DateTime $dateFrom): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getDateTo(): ?\DateTime`
- `setDateTo(?\DateTime $dateTo): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `getSections(): array`
- `setSections(array $sections): PatientDocuments\PatientDocumentCreateCCDAEvent`
- `addSection(string $section)`
- `getSectionsAsString(): string`
- `getComponentsAsString(): string`
- `getDocumentType()`
- `setDocumentType($documentType)`

</details>

In-tree module examples: `EVENT_NAME_CCDA_CREATE` → [`interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php:41`](../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php#L41)

### PatientDocuments\\PatientDocumentEvent

`OpenEMR\Events\PatientDocuments\PatientDocumentEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientDocumentEvent.php:17`](../../src/Events/PatientDocuments/PatientDocumentEvent.php#L17)

**Note:** Dispatched from the Smarty plugin `{dispatchPatientDocumentEvent}` as a plain `GenericEvent`, not this class. Type-hint your listener as `GenericEvent`. Render event: echo HTML.

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTIONS_RENDER_FAX_ANCHOR` | `documents.actions.render.fax.anchor` | [`library/smarty/plugins/function.dispatchPatientDocumentEvent.php:51`](../../library/smarty/plugins/function.dispatchPatientDocumentEvent.php#L51) `smarty_function_dispatchPatientDocumentEvent()` |
| `JAVASCRIPT_READY_FAX_DIALOG` | `documents.javascript.fax.dialog` | [`library/smarty/plugins/function.dispatchPatientDocumentEvent.php:49`](../../library/smarty/plugins/function.dispatchPatientDocumentEvent.php#L49) `smarty_function_dispatchPatientDocumentEvent()` |

In-tree module examples: `ACTIONS_RENDER_FAX_ANCHOR` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:347`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L347); `JAVASCRIPT_READY_FAX_DIALOG` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:348`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L348)

### PatientDocuments\\PatientDocumentStoreOffsite

`OpenEMR\Events\PatientDocuments\PatientDocumentStoreOffsite` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientDocumentStoreOffsite.php:17`](../../src/Events/PatientDocuments/PatientDocumentStoreOffsite.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `REMOTE_STORAGE_LOCATION` | `documents.remote.storage.location` | [`library/classes/Document.class.php:1068`](../../library/classes/Document.class.php#L1068) `Document::createDocument` |

<details><summary>Listener API</summary>

- `__construct(mixed $data)`
- `getData()`
- `setRemoteFileName(string $filename): void`
- `getRemoteFileName(): string`
- `setRemoteMimeType(string $mimeType): void`
- `getRemoteMimeType(): string`
- `setRemoteCategory($category): void`
- `getRemoteCategory(): mixed`
- `setPatientId(string $patientId): void`
- `getPatientId(): mixed`

</details>

### PatientDocuments\\PatientDocumentTreeViewFilterEvent

`OpenEMR\Events\PatientDocuments\PatientDocumentTreeViewFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientDocumentTreeViewFilterEvent.php:21`](../../src/Events/PatientDocuments/PatientDocumentTreeViewFilterEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `patient.document.tree.view.filter` | [`controllers/C_Document.class.php:1392`](../../controllers/C_Document.class.php#L1392) `C_Document::array_recurse` |

<details><summary>Listener API</summary>

- `__construct()`
- `getCategoryTreeNode(): \CategoryTree`
- `setCategoryTreeNode(\CategoryTree $categoryTreeNode): PatientDocuments\PatientDocumentTreeViewFilterEvent`
- `getHtmlTreeNode(): \HTML_TreeNode`
- `setHtmlTreeNode(\HTML_TreeNode $htmlTreeNode): PatientDocuments\PatientDocumentTreeViewFilterEvent`
- `getPid()`
- `setPid($pid)`
- `getDocumentId()`
- `setDocumentId($documentId)`
- `getDocumentName()`
- `setDocumentName($documentName)`
- `getCategoryId()`
- `setCategoryId($categoryId)`
- `getCategoryInfo(): array`
- `setCategoryInfo(array $categoryInfo): PatientDocuments\PatientDocumentTreeViewFilterEvent`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php:41`](../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php#L41)

### PatientDocuments\\PatientDocumentViewCCDAEvent

`OpenEMR\Events\PatientDocuments\PatientDocumentViewCCDAEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientDocumentViewCCDAEvent.php:21`](../../src/Events/PatientDocuments/PatientDocumentViewCCDAEvent.php#L21)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `patient.ccda.view` | [`ccr/display.php:84`](../../ccr/display.php#L84) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct()`
- `getCcdaId(): int`
- `setCcdaId(int $ccdaId): PatientDocuments\PatientDocumentViewCCDAEvent`
- `getDocumentId(): int`
- `setDocumentId(int $documentId): PatientDocuments\PatientDocumentViewCCDAEvent`
- `getStylesheetPath(): string`
- `setStylesheetPath(string $stylesheetPath): PatientDocuments\PatientDocumentViewCCDAEvent`
- `getCcdaType(): string`
- `setCcdaType(string $ccdaType): PatientDocuments\PatientDocumentViewCCDAEvent`
- `getContent(): string`
- `setContent(string $content): PatientDocuments\PatientDocumentViewCCDAEvent`
- `getFormat(): string`
- `setFormat(string $format): PatientDocuments\PatientDocumentViewCCDAEvent`
- `shouldIgnoreUserPreferences(): bool`
- `setIgnoreUserPreferences(bool $ignoreUserPreferences): PatientDocuments\PatientDocumentViewCCDAEvent`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php:41`](../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/CCDAEventsSubscriber.php#L41)

### PatientDocuments\\PatientRetrieveOffsiteDocument

`OpenEMR\Events\PatientDocuments\PatientRetrieveOffsiteDocument` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientDocuments/PatientRetrieveOffsiteDocument.php:18`](../../src/Events/PatientDocuments/PatientRetrieveOffsiteDocument.php#L18)

| Constant | Name | Dispatched in |
|---|---|---|
| `REMOTE_DOCUMENT_LOCATION` | `remote.document.retrieve.location` | [`controllers/C_Document.class.php:854`](../../controllers/C_Document.class.php#L854) `C_Document::retrieve_action` |

<details><summary>Listener API</summary>

- `__construct(string $url, ?\Document $document = null)`
- `getOpenEMRDocument(): ?\Document` — Returns the OpenEMR document class that represents this document in the file system
- `getOpenEMRDocumentUrl(): string`
- `setOffsiteUrl(string $offsiteUrl): void`
- `getOffsiteUrl()`

</details>

## PatientFinder

### PatientFinder\\PatientFinderColumnRegistrationEvent

`OpenEMR\Events\PatientFinder\PatientFinderColumnRegistrationEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientFinder/PatientFinderColumnRegistrationEvent.php:38`](../../src/Events/PatientFinder/PatientFinderColumnRegistrationEvent.php#L38)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientFinder.registerColumns` | [`src/Services/PatientFinder/PatientFinderColumnList.php:73`](../../src/Services/PatientFinder/PatientFinderColumnList.php#L73) `Services\PatientFinder\PatientFinderColumnList::moduleColumnKeys`<br>[`src/Services/PatientFinder/PatientFinderColumnRegistryFactory.php:138`](../../src/Services/PatientFinder/PatientFinderColumnRegistryFactory.php#L138) `Services\PatientFinder\PatientFinderColumnRegistryFactory::create` |

<details><summary>Listener API</summary>

- `__construct(Services\PatientFinder\PatientFinderColumnRegistry $registry, Services\PatientFinder\PatientFinderColumnList $columnList = Services\PatientFinder\PatientFinderColumnList::PatientList)`
- `getColumnList(): Services\PatientFinder\PatientFinderColumnList` — The list the registry's columns were seeded from.
- `getRegistry(): Services\PatientFinder\PatientFinderColumnRegistry`
- `addColumn(Services\PatientFinder\PatientFinderColumn $column): void` — Convenience passthrough so a listener can add a column without first reaching for the registry.
- `removeColumn(string $key): void` — Convenience passthrough so a listener can hide a core column (e.g. SSN) without first reaching for the registry.

</details>

### PatientFinder\\PatientFinderFilterEvent

`OpenEMR\Events\PatientFinder\PatientFinderFilterEvent` — extends `AbstractBoundFilterEvent` — [`src/Events/PatientFinder/PatientFinderFilterEvent.php:23`](../../src/Events/PatientFinder/PatientFinderFilterEvent.php#L23)

> Event object for creating custom patient filters for patient finder

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientFinder.customFilter` | [`src/Services/PatientFinder/PatientFinderDetailService.php:252`](../../src/Services/PatientFinder/PatientFinderDetailService.php#L252) `Services\PatientFinder\PatientFinderDetailService::finderFilter`<br>[`src/Services/PatientFinder/PatientFinderQueryService.php:292`](../../src/Services/PatientFinder/PatientFinderQueryService.php#L292) `Services\PatientFinder\PatientFinderQueryService::dispatchFilter` |

<details><summary>Listener API</summary>

- `__construct(BoundFilter $boundFilter, $displayedColumns, $userColumnFilters = [])`
- `getDisplayedColumns()`
- `getUserColumnFilters()` — Get an array of column filters

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/zend_modules/module/PatientFilter/Module.php:70`](../../interface/modules/zend_modules/module/PatientFilter/Module.php#L70)

### PatientFinder\\PatientFinderRowEnrichEvent

`OpenEMR\Events\PatientFinder\PatientFinderRowEnrichEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientFinder/PatientFinderRowEnrichEvent.php:34`](../../src/Events/PatientFinder/PatientFinderRowEnrichEvent.php#L34)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientFinder.enrichRows` | [`src/Services/PatientFinder/PatientFinderQueryService.php:388`](../../src/Services/PatientFinder/PatientFinderQueryService.php#L388) `Services\PatientFinder\PatientFinderQueryService::dispatchEnrich` |

<details><summary>Listener API</summary>

- `__construct(array $pids, array $columns)`
- `getPids(): array`
- `getColumns(): array` — The enriched columns the finder is asking listeners to populate.
- `setValue(int $pid, string $columnKey, string $value): void` — Supply a single cell value for one patient and one column.
- `addValues(array $values): void` — Merge a batch of values at once: pid => (column key => value).
- `getValuesForPid(int $pid): array` — The collected values for a given pid (column key => value), or an empty array when nothing was supplied for it.
- `getAllValues(): array`

</details>

## PatientPortal

### PatientPortal\\AppointmentFilterEvent

`OpenEMR\Events\PatientPortal\AppointmentFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientPortal/AppointmentFilterEvent.php:19`](../../src/Events/PatientPortal/AppointmentFilterEvent.php#L19)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `home.appointment.filter` | [`portal/home.php:143`](../../portal/home.php#L143) `(file scope)`<br>[`portal/home.php:178`](../../portal/home.php#L178) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(array $dbRecord, array $appointment)`
- `getDbRecord(): array`
- `setDbRecord(array $dbRecord): PatientPortal\AppointmentFilterEvent`
- `getAppointment(): array`
- `setAppointment(array $appointment): PatientPortal\AppointmentFilterEvent`

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthPatientPortalController.php:32`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthPatientPortalController.php#L32)

### PatientPortal\\RenderEvent

`OpenEMR\Events\PatientPortal\RenderEvent` — extends `Symfony\Component\EventDispatcher\GenericEvent` — [`src/Events/PatientPortal/RenderEvent.php:21`](../../src/Events/PatientPortal/RenderEvent.php#L21)

**Note:** Dispatched from Twig, not PHP: `templates/portal/home.html.twig` calls `{{ fireEvent(eventNames.…) }}` (lines 489, 541, 673, 977), and `portal/home.php:403` maps the constants into `eventNames`. `fireEvent` passes a plain `GenericEvent` and captures whatever the listener echoes into the page.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_SECTION_RENDER_POST` | `home.section.render.post` | see note |
| `EVENT_SCRIPTS_RENDER_PRE` | `home.scripts.render.pre` | see note |
| `EVENT_DASHBOARD_INJECT_CARD` | `home.dashboard.inject.card` | see note |
| `EVENT_DASHBOARD_RENDER_SCRIPTS` | `home.dashboard.render.scripts` | see note |

Core listeners: `EVENT_SECTION_RENDER_POST` → [`src/FHIR/SMART/Subscriber/PortalSmartLaunchSubscriber.php:59`](../../src/FHIR/SMART/Subscriber/PortalSmartLaunchSubscriber.php#L59); `EVENT_DASHBOARD_INJECT_CARD` → [`src/FHIR/SMART/Subscriber/PortalSmartLaunchSubscriber.php:59`](../../src/FHIR/SMART/Subscriber/PortalSmartLaunchSubscriber.php#L59)

In-tree module examples: `EVENT_SECTION_RENDER_POST` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthPatientPortalController.php:33`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthPatientPortalController.php#L33)

## PatientReport

### PatientReport\\PatientReportEvent

`OpenEMR\Events\PatientReport\PatientReportEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientReport/PatientReportEvent.php:18`](../../src/Events/PatientReport/PatientReportEvent.php#L18)

**Note:** Core dispatches a plain `Symfony\Component\EventDispatcher\GenericEvent` under these names, not this class; the class only holds the names. Type-hint your listener as `GenericEvent`. Render event: echo HTML.

| Constant | Name | Dispatched in |
|---|---|---|
| `ACTIONS_RENDER_POST` | `patientReport.actions.render.post` | [`interface/patient_file/report/patient_report.php:274`](../../interface/patient_file/report/patient_report.php#L274) `(file scope)` |
| `JAVASCRIPT_READY_POST` | `patientReport.javascript.load.post` | [`interface/patient_file/report/patient_report.php:777`](../../interface/patient_file/report/patient_report.php#L777) `(file scope)` |

In-tree module examples: `ACTIONS_RENDER_POST` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:344`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L344); `JAVASCRIPT_READY_POST` → [`interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php:345`](../../interface/modules/custom_modules/oe-module-faxsms/openemr.bootstrap.php#L345)

### PatientReport\\PatientReportFilterEvent

`OpenEMR\Events\PatientReport\PatientReportFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/PatientReport/PatientReportFilterEvent.php:20`](../../src/Events/PatientReport/PatientReportFilterEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `FILTER_PORTAL_TWIG_DATA` | `patientReport.filter.portal.twig.data` | [`portal/report/portal_patient_report.php:129`](../../portal/report/portal_patient_report.php#L129) `(file scope)` |
| `FILTER_PORTAL_HEALTHSNAPSHOT_TWIG_DATA` | `home.filter.portal.healthsnapshot.twig.data` | [`portal/home.php:352`](../../portal/home.php#L352) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct()`
- `populateData(array $data): void` — Populates the data elements for this filtered event.
- `setDataElement(int|string $key, mixed $data): void` — Sets the data elements that are being filtered by this array.
- `getDataElement(int|string $key): mixed`
- `removeDataElement(int|string $key)` — Removes a data element from the filtered data.
- `clearData()` — Removes the data elements from the filtered data.
- `getDataAsArray(): array`

</details>

## PatientSelect

### PatientSelect\\PatientSelectFilterEvent

`OpenEMR\Events\PatientSelect\PatientSelectFilterEvent` — extends `AbstractBoundFilterEvent` — [`src/Events/PatientSelect/PatientSelectFilterEvent.php:22`](../../src/Events/PatientSelect/PatientSelectFilterEvent.php#L22)

> Event object for creating custom patient filters for patient select (New/Search) results

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `patientSelect.customFilter` | [`interface/main/finder/patient_select.php:230`](../../interface/main/finder/patient_select.php#L230) `(file scope)` |

## Referral

### Referral\\ReferralDirectNoticeEvent

`OpenEMR\Events\Referral\ReferralDirectNoticeEvent` (final) — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Referral/ReferralDirectNoticeEvent.php:23`](../../src/Events/Referral/ReferralDirectNoticeEvent.php#L23)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `referral.direct_notice` | [`src/Services/ReferralNoticeService.php:110`](../../src/Services/ReferralNoticeService.php#L110) `Services\ReferralNoticeService::byDirect` |

<details><summary>Listener API</summary>

- property `int $referralId`
- property `int $patientId`
- property `string $directAddress`
- property `?int $userId`
- `__construct(int $referralId, int $patientId, string $directAddress, ?int $userId)`
- `sent(string $messageId): void` — The notice went out, under the message id the Direct server queued it with.
- `sentUnlogged(): void` — The Direct server queued the notice, but it couldn't be logged, so its id and delivery are unknown here. It went out: staff must not send it again.
- `wasSentUnlogged(): bool` — Whether the notice was queued but couldn't be logged.
- `failed(string $reason): void` — The notice couldn't be sent, for this reason, which staff are shown.
- `messageId(): ?string` — The id the Direct server queued the notice under, once sent.
- `failure(): ?string` — Why the notice couldn't be sent, once it failed.
- `wasHandled(): bool` — Whether a listener sent the notice or said why it couldn't.

</details>

In-tree module examples: `EVENT_NAME` → [`interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/ReferralNoticeSubscriber.php:70`](../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Listener/ReferralNoticeSubscriber.php#L70)

## RestApiExtend

### RestApiExtend\\RestApiCreateEvent

`OpenEMR\Events\RestApiExtend\RestApiCreateEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/RestApiExtend/RestApiCreateEvent.php:8`](../../src/Events/RestApiExtend/RestApiCreateEvent.php#L8)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `restConfig.route_map.create` | [`src/RestControllers/FHIR/Finder/FhirRouteFinder.php:31`](../../src/RestControllers/FHIR/Finder/FhirRouteFinder.php#L31) `RestControllers\FHIR\Finder\FhirRouteFinder::find`<br>[`src/RestControllers/Finder/PortalRouteFinder.php:33`](../../src/RestControllers/Finder/PortalRouteFinder.php#L33) `RestControllers\Finder\PortalRouteFinder::find`<br>[`src/RestControllers/Finder/StandardRouteFinder.php:37`](../../src/RestControllers/Finder/StandardRouteFinder.php#L37) `RestControllers\Finder\StandardRouteFinder::find` |

<details><summary>Listener API</summary>

- `__construct($route_map, $fhir_route_map, $portal_route_map, $restRequest = null)`
- `getRouteMap()`
- `getFHIRRouteMap()`
- `getPortalRouteMap()`
- `addToRouteMap($route, $action)`
- `addToFHIRRouteMap($route, $action)`
- `addToPortalRouteMap($route, $action)`
- `getRestRequest(): Common\Http\HttpRestRequest`
- `setRestRequest(Common\Http\HttpRestRequest $restRequest): void`

</details>

### RestApiExtend\\RestApiResourceServiceEvent

`OpenEMR\Events\RestApiExtend\RestApiResourceServiceEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/RestApiExtend/RestApiResourceServiceEvent.php:7`](../../src/Events/RestApiExtend/RestApiResourceServiceEvent.php#L7)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `restapi.service.get` | [`src/RestControllers/RestControllerHelper.php:885`](../../src/RestControllers/RestControllerHelper.php#L885) `RestControllers\RestControllerHelper::filterServiceClassForResource` |

<details><summary>Listener API</summary>

- `__construct($resource, $serviceClass)`
- `getResource(): string`
- `setResource(string $resource): RestApiExtend\RestApiResourceServiceEvent`
- `getServiceClass(): ?string`
- `setServiceClass(?string $serviceClass): RestApiExtend\RestApiResourceServiceEvent`

</details>

### RestApiExtend\\RestApiScopeEvent

`OpenEMR\Events\RestApiExtend\RestApiScopeEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/RestApiExtend/RestApiScopeEvent.php:17`](../../src/Events/RestApiExtend/RestApiScopeEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_TYPE_GET_SUPPORTED_SCOPES` | `api.scope.get-supported-scopes` | [`src/Common/Auth/OpenIDConnect/Repositories/ScopeRepository.php:273`](../../src/Common/Auth/OpenIDConnect/Repositories/ScopeRepository.php#L273) `Common\Auth\OpenIDConnect\Repositories\ScopeRepository::getCurrentSmartScopes` |

Other constants: `API_TYPE_STANDARD` = `standard`, `API_TYPE_FHIR` = `fhir`

<details><summary>Listener API</summary>

- `__construct()`
- `getScopes(): array`
- `setScopes(array $scopes): RestApiExtend\RestApiScopeEvent`
- `addScope($context, $resource, $permission): void`
- `getApiType(): string`
- `setApiType(string $apiType): RestApiExtend\RestApiScopeEvent`
- `setSystemScopesEnabled(bool $areSystemScopesEnabled): RestApiExtend\RestApiScopeEvent`
- `isSystemScopesEnabled(): bool`

</details>

### RestApiExtend\\RestApiSecurityCheckEvent

`OpenEMR\Events\RestApiExtend\RestApiSecurityCheckEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/RestApiExtend/RestApiSecurityCheckEvent.php:22`](../../src/Events/RestApiExtend/RestApiSecurityCheckEvent.php#L22)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `api.route.security.check` | [`src/Common/Http/HttpRestRouteHandler.php:182`](../../src/Common/Http/HttpRestRouteHandler.php#L182) `Common\Http\HttpRestRouteHandler::checkSecurity` |

<details><summary>Listener API</summary>

- `__construct(?Common\Http\HttpRestRequest $restRequest = null)`
- `setRestRequest(Common\Http\HttpRestRequest $restRequest): void`
- `getRestRequest(): Common\Http\HttpRestRequest`
- `setScopeType(string $scopeType)`
- `getScopeType(): string`
- `setResource(string $resource)`
- `getResource(): string`
- `setPermission(string $permission)`
- `getPermission(): string`
- `hasSecurityCheckFailedResponse(): bool`
- `getSecurityCheckFailedResponse(): ?\Psr\Http\Message\ResponseInterface`
- `setSecurityCheckFailedResponse(\Psr\Http\Message\ResponseInterface $response)`
- `shouldSkipSecurityCheck()`
- `skipSecurityCheck(bool $shouldSecuritySkip)`

</details>

Core listeners: `EVENT_HANDLE` → [`src/RestControllers/Subscriber/AuthorizationListener.php:45`](../../src/RestControllers/Subscriber/AuthorizationListener.php#L45)

## Services

### Services\\DornLabEvent

`OpenEMR\Events\Services\DornLabEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Services/DornLabEvent.php:15`](../../src/Events/Services/DornLabEvent.php#L15)

**Note:** `GEN_BARCODE` has no dispatcher anywhere in the tree.

| Constant | Name | Dispatched in |
|---|---|---|
| `GEN_HL7_ORDER` | `dorn.gen_hl7_order` | [`interface/forms/procedure_order/common.php:344`](../../interface/forms/procedure_order/common.php#L344) `(file scope)` |
| `GEN_BARCODE` | `dorn.gen_barcode` | _not dispatched by core_ |
| `SEND_ORDER` | `dorn.send_order` | [`interface/forms/procedure_order/common.php:389`](../../interface/forms/procedure_order/common.php#L389) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(int $formid, int $ppid, ?string $hl7 = null, ?string $reqStr = null)`
- `setSendOrderResponse(mixed $response): void`
- `getSendOrderResponse(): mixed`
- `getPpid(): int`
- `getFormid(): int`
- `getHl7(): ?string`
- `getReqStr(): ?string`
- `addMessage(string $message): void`
- `getMessagesAsString(string $prefix = '', bool $clear = false): string`
- `getMessages(): array`

</details>

### Services\\LogoFilterEvent

`OpenEMR\Events\Services\LogoFilterEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Services/LogoFilterEvent.php:20`](../../src/Events/Services/LogoFilterEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_NAME` | `logo.filter.url` | [`src/Services/LogoService.php:94`](../../src/Services/LogoService.php#L94) `Services\LogoService::getLogo` |

<details><summary>Listener API</summary>

- `__construct(string $logoType, string $filePath, string $webPath)`
- `getLogoType(): string`
- `getFilePath(): string`
- `getWebPath(): string`
- `setWebPath(string $webPath): Services\LogoFilterEvent`

</details>

### Services\\QuestLabTransmitEvent

`OpenEMR\Events\Services\QuestLabTransmitEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Services/QuestLabTransmitEvent.php:15`](../../src/Events/Services/QuestLabTransmitEvent.php#L15)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_LAB_TRANSMIT` | `lab.transmit` | [`interface/forms/procedure_order/common.php:436`](../../interface/forms/procedure_order/common.php#L436) `(file scope)` |
| `EVENT_LAB_POST_ORDER_LOAD` | `lab.post_order_load` | [`interface/forms/procedure_order/common.php:437`](../../interface/forms/procedure_order/common.php#L437) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($hl7)`
- `getOrder(): string`

</details>

### Services\\ServiceDeleteEvent

`OpenEMR\Events\Services\ServiceDeleteEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Services/ServiceDeleteEvent.php:18`](../../src/Events/Services/ServiceDeleteEvent.php#L18)

**Note:** Only `AppointmentService` dispatches it today. Check `$event->getService()` before acting.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_PRE_DELETE` | `service.delete.pre` | [`src/Services/AppointmentService.php:595`](../../src/Services/AppointmentService.php#L595) `Services\AppointmentService::deleteAppointmentRecord` |
| `EVENT_POST_DELETE` | `service.delete.post` | [`src/Services/AppointmentService.php:608`](../../src/Services/AppointmentService.php#L608) `Services\AppointmentService::deleteAppointmentRecord` |

<details><summary>Listener API</summary>

- `__construct(Services\BaseService $service, int|string|array $recordId)`
- `getService(): Services\BaseService`
- `getRecordId()`

</details>

Core listeners: `EVENT_PRE_DELETE` → [`src/Appointment/VisitList/VisitListDeleteSubscriber.php:39`](../../src/Appointment/VisitList/VisitListDeleteSubscriber.php#L39); `EVENT_POST_DELETE` → [`src/Appointment/VisitList/VisitListDeleteSubscriber.php:39`](../../src/Appointment/VisitList/VisitListDeleteSubscriber.php#L39)

### Services\\ServiceSaveEvent

`OpenEMR\Events\Services\ServiceSaveEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/Services/ServiceSaveEvent.php:18`](../../src/Events/Services/ServiceSaveEvent.php#L18)

**Note:** Every service shares these two names. Check `$event->getService()` (for example `instanceof EncounterService`) before acting. Besides the sites below, `EncounterService` and `PatientIssuesService` dispatch it through `ServiceEventTrait::dispatchSaveEvent()`. A pre-save listener can change the data with `setSaveData()`; core saves what comes back.

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_PRE_SAVE` | `service.save.pre` | [`src/Services/InsuranceService.php:246`](../../src/Services/InsuranceService.php#L246) `Services\InsuranceService::writeUpdate`<br>[`src/Services/InsuranceService.php:338`](../../src/Services/InsuranceService.php#L338) `Services\InsuranceService::insert`<br>[`src/Services/InsuranceService.php:419`](../../src/Services/InsuranceService.php#L419) `Services\InsuranceService::insertImported`<br>[`src/Services/QuestionnaireResponseService.php:520`](../../src/Services/QuestionnaireResponseService.php#L520) `Services\QuestionnaireResponseService::saveQuestionnaireResponse`<br>[`src/Services/SDOH/HistorySdohService.php:422`](../../src/Services/SDOH/HistorySdohService.php#L422) `Services\SDOH\HistorySdohService::update`<br>[`src/Services/SDOH/HistorySdohService.php:449`](../../src/Services/SDOH/HistorySdohService.php#L449) `Services\SDOH\HistorySdohService::insert` |
| `EVENT_POST_SAVE` | `service.save.post` | [`src/Services/InsuranceService.php:287`](../../src/Services/InsuranceService.php#L287) `Services\InsuranceService::writeUpdate`<br>[`src/Services/InsuranceService.php:389`](../../src/Services/InsuranceService.php#L389) `Services\InsuranceService::insert`<br>[`src/Services/InsuranceService.php:427`](../../src/Services/InsuranceService.php#L427) `Services\InsuranceService::insertImported`<br>[`src/Services/PatientTrackerService.php:275`](../../src/Services/PatientTrackerService.php#L275) `Services\PatientTrackerService::manage_tracker_status`<br>[`src/Services/QuestionnaireResponseService.php:558`](../../src/Services/QuestionnaireResponseService.php#L558) `Services\QuestionnaireResponseService::saveQuestionnaireResponse`<br>[`src/Services/SDOH/HistorySdohService.php:432`](../../src/Services/SDOH/HistorySdohService.php#L432) `Services\SDOH\HistorySdohService::update`<br>[`src/Services/SDOH/HistorySdohService.php:461`](../../src/Services/SDOH/HistorySdohService.php#L461) `Services\SDOH\HistorySdohService::insert` |
| — | `(name passed in by caller)` | [`src/Services/Traits/ServiceEventTrait.php:19`](../../src/Services/Traits/ServiceEventTrait.php#L19) `Services\Traits\ServiceEventTrait::dispatchSaveEvent` |

<details><summary>Listener API</summary>

- `__construct(Services\BaseService $service, array $saveData)`
- `getService(): Services\BaseService`
- `getSaveData()`
- `setSaveData($saveData)`

</details>

Core listeners: `EVENT_POST_SAVE` → [`src/Services/FHIR/Subscriber/CalculatedObservationEventsSubscriber.php:25`](../../src/Services/FHIR/Subscriber/CalculatedObservationEventsSubscriber.php#L25); `EVENT_POST_SAVE` → [`src/Services/FHIR/Subscriber/UuidMappingEventsSubscriber.php:55`](../../src/Services/FHIR/Subscriber/UuidMappingEventsSubscriber.php#L55)

## User

### User\\UserCreatedEvent

`OpenEMR\Events\User\UserCreatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/User/UserCreatedEvent.php:17`](../../src/Events/User/UserCreatedEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `user.created` | [`interface/usergroup/usergroup_admin.php:537`](../../interface/usergroup/usergroup_admin.php#L537) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct($userData)`
- `getUserData()`
- `setUserData($userData): void`
- `getUsername(): ?string`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php:36`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php#L36); `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php:56`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php#L56)

### User\\UserEditRenderEvent

`OpenEMR\Events\User\UserEditRenderEvent` — extends `Core\TemplatePageEvent` — [`src/Events/User/UserEditRenderEvent.php:20`](../../src/Events/User/UserEditRenderEvent.php#L20)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_USER_EDIT_RENDER_BEFORE` | `user.edit.render.before` | [`interface/usergroup/user_admin.php:308`](../../interface/usergroup/user_admin.php#L308) `(file scope)`<br>[`interface/usergroup/usergroup_admin_add.php:244`](../../interface/usergroup/usergroup_admin_add.php#L244) `(file scope)` |
| `EVENT_USER_EDIT_RENDER_AFTER` | `user.edit.render.after` | [`interface/usergroup/user_admin.php:712`](../../interface/usergroup/user_admin.php#L712) `(file scope)`<br>[`interface/usergroup/usergroup_admin_add.php:546`](../../interface/usergroup/usergroup_admin_add.php#L546) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(string $pageName, ?int $userId = null, $context = [])`
- `getUserId()`
- `setUserId($userId)`

</details>

In-tree module examples: `EVENT_USER_EDIT_RENDER_AFTER` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php:40`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php#L40)

### User\\UserUpdatedEvent

`OpenEMR\Events\User\UserUpdatedEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/User/UserUpdatedEvent.php:17`](../../src/Events/User/UserUpdatedEvent.php#L17)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_HANDLE` | `user.updated` | [`interface/usergroup/usergroup_admin.php:383`](../../interface/usergroup/usergroup_admin.php#L383) `(file scope)` |

<details><summary>Listener API</summary>

- `__construct(array $dataBeforeUpdate, array $newUserData)`
- `getDataBeforeUpdate(): array`
- `setDataBeforeUpdate(array $dataBeforeUpdate): void`
- `getNewUserData(): array`
- `setNewUserData(array $newUserData): void`
- `getUserId(): mixed`

</details>

In-tree module examples: `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php:37`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/Admin/TeleHealthUserAdminController.php#L37); `EVENT_HANDLE` → [`interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php:57`](../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Controller/TeleHealthVideoRegistrationController.php#L57)

## UserInterface

### UserInterface\\PageHeadingRenderEvent

`OpenEMR\Events\UserInterface\PageHeadingRenderEvent` — extends `Symfony\Contracts\EventDispatcher\Event` — [`src/Events/UserInterface/PageHeadingRenderEvent.php:25`](../../src/Events/UserInterface/PageHeadingRenderEvent.php#L25)

| Constant | Name | Dispatched in |
|---|---|---|
| `EVENT_PAGE_HEADING_RENDER` | `oemrui.page.header.render` | [`src/OeUI/OemrUI.php:192`](../../src/OeUI/OemrUI.php#L192) `OeUI\OemrUI::headingVars` |

<details><summary>Listener API</summary>

- `__construct(string $page_id)`
- `getPageId(): string` — Return the page ID being rendered
- `getPrimaryMenu(): Menu\MenuItems`
- `setPrimaryMenuItem(Menu\MenuItemInterface $item, ?int $position = null): UserInterface\PageHeadingRenderEvent` — Add a new MenuItem to the Primary menu
- `getPrimaryMenuItems(): Menu\MenuItems`
- `getActions(): array`
- `setActions(array $actions): UserInterface\PageHeadingRenderEvent`
- `getTitleNavContent(): string` — Get HTML content to be injected into the title nav area (between the page title and the action buttons)
- `setTitleNavContent(string $content): UserInterface\PageHeadingRenderEvent` — Set HTML content to be injected into the title nav area
- `appendTitleNavContent(string $content): UserInterface\PageHeadingRenderEvent` — Append HTML content to the title nav area

</details>

Core listeners: `EVENT_PAGE_HEADING_RENDER` → [`interface/main/finder/dynamic_finder.php:148`](../../interface/main/finder/dynamic_finder.php#L148); `EVENT_PAGE_HEADING_RENDER` → [`src/OeUI/OemrUI.php:114`](../../src/OeUI/OemrUI.php#L114); `EVENT_PAGE_HEADING_RENDER` → [`src/OeUI/OemrUI.php:118`](../../src/OeUI/OemrUI.php#L118); `EVENT_PAGE_HEADING_RENDER` → [`src/OeUI/OemrUI.php:122`](../../src/OeUI/OemrUI.php#L122)

In-tree module examples: `EVENT_PAGE_HEADING_RENDER` → [`interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php:74`](../../interface/modules/custom_modules/oe-module-dashboard-context/src/Bootstrap.php#L74)

