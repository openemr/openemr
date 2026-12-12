--
--  Comment Meta Language Constructs:
--
--  #IfNotTable
--    argument: table_name
--    behavior: if the table_name does not exist,  the block will be executed

--  #IfTable
--    argument: table_name
--    behavior: if the table_name does exist, the block will be executed

--  #IfColumn
--    arguments: table_name colname
--    behavior:  if the table and column exist,  the block will be executed

--  #IfMissingColumn
--    arguments: table_name colname
--    behavior:  if the table exists but the column does not,  the block will be executed

--  #IfNotColumnType
--    arguments: table_name colname value
--    behavior:  If the table table_name does not have a column colname with a data type equal to value, then the block will be executed

--  #IfNotColumnTypeDefault
--    arguments: table_name colname value value2
--    behavior:  If the table table_name does not have a column colname with a data type equal to value and a default equal to value2, then the block will be executed

--  #IfNotRow
--    arguments: table_name colname value
--    behavior:  If the table table_name does not have a row where colname = value, the block will be executed.

--  #IfNotRow2D
--    arguments: table_name colname value colname2 value2
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2, the block will be executed.

--  #IfNotRow3D
--    arguments: table_name colname value colname2 value2 colname3 value3
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3, the block will be executed.

--  #IfNotRow4D
--    arguments: table_name colname value colname2 value2 colname3 value3 colname4 value4
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3 AND colname4 = value4, the block will be executed.

--  #IfNotRow2Dx2
--    desc:      This is a very specialized function to allow adding items to the list_options table to avoid both redundant option_id and title in each element.
--    arguments: table_name colname value colname2 value2 colname3 value3
--    behavior:  The block will be executed if both statements below are true:
--               1) The table table_name does not have a row where colname = value AND colname2 = value2.
--               2) The table table_name does not have a row where colname = value AND colname3 = value3.

--  #IfRow
--    arguments: table_name colname value
--    behavior:  If the table table_name does have a row where colname = value, the block will be executed.

--  #IfRow2D
--    arguments: table_name colname value colname2 value2
--    behavior:  If the table table_name does have a row where colname = value AND colname2 = value2, the block will be executed.

--  #IfRow3D
--        arguments: table_name colname value colname2 value2 colname3 value3
--        behavior:  If the table table_name does have a row where colname = value AND colname2 = value2 AND colname3 = value3, the block will be executed.

--  #IfRowIsNull
--    arguments: table_name colname
--    behavior:  If the table table_name does have a row where colname is null, the block will be executed.

--  #IfIndex
--    desc:      This function is most often used for dropping of indexes/keys.
--    arguments: table_name colname
--    behavior:  If the table and index exist the relevant statements are executed, otherwise not.

--  #IfNotIndex
--    desc:      This function will allow adding of indexes/keys.
--    arguments: table_name colname
--    behavior:  If the index does not exist, it will be created

--  #EndIf
--    all blocks are terminated with a #EndIf statement.

--  #IfNotListReaction
--    Custom function for creating Reaction List

--  #IfNotListOccupation
--    Custom function for creating Occupation List

--  #IfTextNullFixNeeded
--    desc: convert all text fields without default null to have default null.
--    arguments: none

--  #IfTableEngine
--    desc:      Execute SQL if the table has been created with given engine specified.
--    arguments: table_name engine
--    behavior:  Use when engine conversion requires more than one ALTER TABLE

--  #IfInnoDBMigrationNeeded
--    desc: find all MyISAM tables and convert them to InnoDB.
--    arguments: none
--    behavior: can take a long time.

--  #IfDocumentNamingNeeded
--    desc: populate name field with document names.
--    arguments: none

--  #IfUpdateEditOptionsNeeded
--    desc: Change Layout edit options.
--    arguments: mode(add or remove) layout_form_id the_edit_option comma_separated_list_of_field_ids

--  #IfVitalsDatesNeeded
--    desc: Change date from zeroes to date of vitals form creation.
--    arguments: none

--  #IfMBOEncounterNeeded
--    desc: Add encounter to the form_misc_billing_options table
--    arguments: none

-- Fix swapped SNOMED CT codes for the administrative_sex list (see #13767).
-- 248153007 is Male (finding), 248152002 is Female (finding); the seed had them reversed.

-- Lookups by encounter alone, and questionnaire answers by response_id, read the whole table without these (#14863).

-- Statement log: one row for each visit on each statement sent. Sites that already have the table
-- (same definition) keep it and its rows.
#IfNotTable patient_statements
CREATE TABLE `patient_statements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pid` bigint(20) NOT NULL COMMENT 'patient_data.pid of the patient the statement went to',
  `encounter` bigint(20) DEFAULT NULL COMMENT 'form_encounter.encounter of the visit (invoice) on the statement',
  `statement_date` date NOT NULL COMMENT 'day the statement was sent; the visit''s form_encounter.last_stmt_date',
  `method` enum('mail','email','portal','other') NOT NULL DEFAULT 'mail' COMMENT 'how it went out: mail (printed, downloaded or PDF), email or portal',
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'balance of the visit shown on the statement',
  `document_id` bigint(20) unsigned DEFAULT NULL COMMENT 'documents.id of the statement saved to the patient''s documents, shared by the statement''s visits; NULL for the portal',
  `created_by` bigint(20) NOT NULL COMMENT 'users.id of who ran the statements',
  `created_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'when the row was written',
  PRIMARY KEY (`id`),
  KEY `idx_pid_date` (`pid`, `statement_date`),
  KEY `idx_pid_encounter` (`pid`, `encounter`)
) ENGINE=InnoDB COMMENT='Patient statements sent: one row for each visit on each statement';
#EndIf

-- A charge's own referring and ordering provider, for a service line referred or ordered by
-- another provider than the encounter's (837P loops 2420F and 2420E).
#IfMissingColumn billing referring_provider_id
ALTER TABLE `billing` ADD COLUMN `referring_provider_id` bigint(20) DEFAULT NULL COMMENT 'users.id of the provider who referred this charge; empty means the referring provider of the encounter';
#EndIf

#IfMissingColumn billing ordering_provider_id
ALTER TABLE `billing` ADD COLUMN `ordering_provider_id` bigint(20) DEFAULT NULL COMMENT 'users.id of the provider who ordered this charge; empty means the ordering provider of the encounter';
#EndIf

-- v_database 595: the clinical task list (#15721). A task gets a due date and can wait in a work
-- queue; its notes and the history of its changes are kept in task_note; task_queue_member says
-- who works each queue, from the Task Queues list.
#IfMissingColumn task due_date
ALTER TABLE `task` ADD `due_date` datetime DEFAULT NULL COMMENT 'FHIR Task.restriction.period.end: when the work is due';
#EndIf

#IfMissingColumn task queue
ALTER TABLE `task` ADD `queue` varchar(63) DEFAULT NULL COMMENT 'list_options.option_id in list task_queue: the work queue the task waits in; its owner, when set, is who took it';
#EndIf

#IfNotIndex task queue
CREATE INDEX `queue` ON `task` (`queue`, `status`);
#EndIf

#IfNotIndex task due_date
CREATE INDEX `due_date` ON `task` (`due_date`);
#EndIf

#IfNotTable task_note
CREATE TABLE `task_note` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `task_id` bigint(20) NOT NULL COMMENT 'task.id',
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'when the note was written or the change made',
  `author_id` bigint(20) DEFAULT NULL COMMENT 'users.id of who wrote it or made the change; NULL when an API client or OpenEMR itself did',
  `kind` varchar(15) NOT NULL DEFAULT 'note' COMMENT 'note (FHIR Task.note), or the change it records: created, status, owner, queue, priority or due',
  `old_value` varchar(255) DEFAULT NULL COMMENT 'a change: the value before',
  `new_value` varchar(255) DEFAULT NULL COMMENT 'a change: the value after',
  `text` text COMMENT 'the note, or why the change was made',
  PRIMARY KEY (`id`),
  KEY `task_id` (`task_id`, `id`)
) ENGINE=InnoDB COMMENT='A task''s notes and the history of its changes, oldest first';
#EndIf

#IfNotTable task_queue_member
CREATE TABLE `task_queue_member` (
  `queue` varchar(63) NOT NULL COMMENT 'list_options.option_id in list task_queue',
  `user_id` bigint(20) NOT NULL COMMENT 'users.id of a user who works the queue',
  PRIMARY KEY (`queue`, `user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB COMMENT='Who works each task queue: their task list shows the queue''s tasks';
#EndIf

-- Each option on its own, so an upgrade stopped part way adds the rest when run again.
#IfNotRow2D list_options list_id lists option_id task_queue
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('lists', 'task_queue', 'Task Queues', 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task_queue option_id front_desk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'front_desk', 'Front Desk', 10, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task_queue option_id nursing
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'nursing', 'Nursing', 20, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task_queue option_id providers
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'providers', 'Providers', 30, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task_queue option_id records
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'records', 'Medical Records', 40, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task_queue option_id billing
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'billing', 'Billing', 50, 0, 1);
#EndIf

-- v_database 596: tasks that repeat, escalate and open on their own (#15721). Closing a repeating
-- task makes the next one; task_queue_setting says when a queue's overdue tasks escalate; the
-- Task_Sweep background service escalates them and opens tasks for the task_source rows turned on.
#IfMissingColumn task recurrence
ALTER TABLE `task` ADD `recurrence` varchar(15) DEFAULT NULL COMMENT 'how often the work repeats: daily, weekly, every-2-weeks, monthly, quarterly or yearly; closing the task makes the next one';
#EndIf

#IfNotTable task_queue_setting
CREATE TABLE `task_queue_setting` (
  `queue` varchar(63) NOT NULL COMMENT 'list_options.option_id in list task_queue',
  `escalate_after_hours` int(11) DEFAULT NULL COMMENT 'how long a task in the queue may be overdue before it is escalated; NULL: never',
  `escalate_to` varchar(63) DEFAULT NULL COMMENT 'the queue a task still overdue at STAT moves to; NULL: it stays',
  PRIMARY KEY (`queue`)
) ENGINE=InnoDB COMMENT='How each task queue escalates its overdue tasks, set by administrators';
#EndIf

#IfMissingColumn task escalated_at
ALTER TABLE `task` ADD `escalated_at` datetime DEFAULT NULL COMMENT 'when OpenEMR last escalated the task for being overdue; the next step waits its queue''s wait from then';
#EndIf

#IfMissingColumn task source
ALTER TABLE `task` ADD `source` varbinary(127) DEFAULT NULL COMMENT 'what made the task when OpenEMR or a module did, such as result:{procedure_report_id} or a module''s own key; one task per source';
#EndIf

#IfNotIndex task source
CREATE UNIQUE INDEX `source` ON `task` (`source`);
#EndIf

#IfNotTable task_source
CREATE TABLE `task_source` (
  `source` varchar(31) NOT NULL COMMENT 'what OpenEMR opens tasks for: result (results waiting for review) or patient-request (what patients send for staff review)',
  `enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'whether tasks are opened for it',
  `queue` varchar(63) DEFAULT NULL COMMENT 'list_options.option_id in list task_queue: where its tasks wait when no one in particular gets them',
  `last_id` bigint(20) NOT NULL DEFAULT 0 COMMENT 'the last source row looked at; set to the newest when it is turned on, so only what arrives after gets a task',
  PRIMARY KEY (`source`)
) ENGINE=InnoDB COMMENT='The tasks OpenEMR opens on its own, set by administrators';
#EndIf

#IfNotRow task_source source result
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`) VALUES ('result', 0, 'providers', 0);
#EndIf

#IfNotRow task_source source patient-request
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`) VALUES ('patient-request', 0, 'records', 0);
#EndIf

#IfMissingColumn task snoozed_until
ALTER TABLE `task` ADD `snoozed_until` datetime DEFAULT NULL COMMENT 'FHIR Task.restriction.period.start: the task stays out of inboxes until then (snoozed); NULL: not snoozed';
#EndIf

#IfNotTable task_seen
CREATE TABLE `task_seen` (
  `task_id` bigint(20) NOT NULL COMMENT 'task.id',
  `user_id` bigint(20) NOT NULL COMMENT 'users.id',
  `version` int(11) NOT NULL COMMENT 'the task.version the user last saw; -1 when they marked it unread',
  PRIMARY KEY (`task_id`, `user_id`)
) ENGINE=InnoDB COMMENT='Which version of each task each user last saw, so what others change since shows as new';
#EndIf

#IfNotTable task_coverage
CREATE TABLE `task_coverage` (
  `user_id` bigint(20) NOT NULL COMMENT 'users.id of who is away',
  `covered_by` bigint(20) NOT NULL COMMENT 'users.id of who works their tasks and queues meanwhile',
  `starts_on` date NOT NULL COMMENT 'the first day away',
  `ends_on` date NOT NULL COMMENT 'the last day away',
  PRIMARY KEY (`user_id`),
  KEY `covered_by` (`covered_by`, `starts_on`, `ends_on`)
) ENGINE=InnoDB COMMENT='Who covers each user''s tasks while they are away, and when';
#EndIf

#IfNotTable task_template
CREATE TABLE `task_template` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(63) NOT NULL COMMENT 'the name staff choose it by',
  `description` text NOT NULL COMMENT 'what a task made from it asks for',
  `priority` varchar(31) NOT NULL DEFAULT 'routine' COMMENT 'FHIR Task.priority code',
  `queue` varchar(63) DEFAULT NULL COMMENT 'list_options.option_id in list task_queue: where its tasks wait',
  `due_days` int(11) DEFAULT NULL COMMENT 'a task made from it is due this many days later; NULL: no due date',
  `recurrence` varchar(15) DEFAULT NULL COMMENT 'how often its tasks repeat, as task.recurrence',
  `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'whether it is offered',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='Ready-made tasks staff start from, set by administrators';
#EndIf

-- Registered after every task table and column it reads, so a background run can't start the sweep before them.
#IfNotRow background_services name Task_Sweep
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES ('Task_Sweep', 'Task Escalation, Repeats and Automatic Tasks', 1, 0, '2026-01-01 00:00:00', 5, 'OpenEMR\\Task\\TaskSweep::runBackgroundService', NULL, 100);
#EndIf
