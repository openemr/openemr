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

-- jwt_grant_history: make each jti unique per client, so concurrent requests with the same
-- client assertion record it once, and widen jti so a long one is stored whole.
-- First remove duplicate rows, keeping per client and jti the row that stays in force longest:
-- a NULL jti_exp never expires, then the latest jti_exp, then the newest id. The join matches jti
-- byte for byte, as the new key does.
#IfMissingColumn jwt_grant_history jti_sha256
DELETE old FROM jwt_grant_history old
    INNER JOIN jwt_grant_history keep
        ON old.client_id = keep.client_id AND old.jti = keep.jti
        AND CAST(old.jti AS binary) = CAST(keep.jti AS binary)
        AND (
            (keep.jti_exp IS NULL AND old.jti_exp IS NOT NULL)
            OR keep.jti_exp > old.jti_exp
            OR (keep.jti_exp <=> old.jti_exp AND old.id < keep.id)
        );
#EndIf

#IfIndex jwt_grant_history jti
ALTER TABLE `jwt_grant_history` DROP INDEX `jti`;
#EndIf

#IfMissingColumn jwt_grant_history jti_sha256
ALTER TABLE `jwt_grant_history`
    MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT 'Surrogate id of the grant history row',
    MODIFY `jti` varchar(512) NOT NULL COMMENT 'JWT id, unique per client',
    ADD COLUMN `jti_sha256` binary(32) GENERATED ALWAYS AS (UNHEX(SHA2(`jti`, 256))) STORED COMMENT 'SHA-256 of jti, so the unique key covers the whole value',
    ADD UNIQUE KEY `uq_client_jti_hash` (`client_id`, `jti_sha256`);
#EndIf

-- Lets the hourly purge find expired rows without reading the whole table.
#IfNotIndex jwt_grant_history jti_exp
CREATE INDEX `jti_exp` ON `jwt_grant_history` (`jti_exp`);
#EndIf

#IfNotRow background_services name JWT_Grant_History_Purge
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES
('JWT_Grant_History_Purge', 'Purge Expired JWT Grant History', 1, 0, '2021-01-18 11:25:10', 60, 'OpenEMR\\Common\\Auth\\OpenIDConnect\\Repositories\\JWTRepository::runBackgroundService', NULL, 100);
#EndIf

-- v_database 596: patient flags. Practices define flags (patient_flag_definition) and their
-- answers (patient_flag_option); each patient's current answer is in patient_flag, and every
-- change in patient_flag_history.
#IfNotTable patient_flag_definition
CREATE TABLE `patient_flag_definition` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Surrogate key',
  `uuid` binary(16) DEFAULT NULL COMMENT 'Identifies the definition outside OpenEMR; issued through uuid_registry',
  `title` varchar(255) NOT NULL COMMENT 'Name staff see, e.g. Controlled substance; translated for display like list labels',
  `description` text COMMENT 'What the flag means and when to set it, for staff and administrators',
  `abbreviation` varchar(10) NOT NULL DEFAULT '' COMMENT 'Short badge label, 3 to 5 letters, e.g. CS',
  `code_system` varchar(64) DEFAULT NULL COMMENT 'Code system of code, so questionnaires and decision rules can name the flag across sites; NULL when not coded',
  `code` varchar(64) DEFAULT NULL COMMENT 'Code naming the flag within code_system; NULL when not coded',
  `aco_spec` varchar(63) NOT NULL DEFAULT '' COMMENT 'section|value of the access control object a user needs to see this flag; empty means no restriction beyond seeing patient flags',
  `requires_reason` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 when a note must be entered whenever the flag is set',
  `valid_for_days` int(11) DEFAULT NULL COMMENT 'Days an answer lasts before it lapses to unanswered; NULL never lapses',
  `show_in_header` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 to show the badge near the patient name on patient screens',
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT 'Display order and badge priority, lowest first',
  `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 retires the flag: kept for history, no longer offered or shown',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uuid` (`uuid`),
  UNIQUE KEY `code_system_code` (`code_system`,`code`),
  KEY `active_seq` (`active`,`seq`)
) ENGINE=InnoDB COMMENT='Kinds of patient flags a practice uses, e.g. Controlled substance or Flu Vaccine';
#EndIf

#IfNotTable patient_flag_option
CREATE TABLE `patient_flag_option` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Surrogate key',
  `flag_definition_id` bigint(20) NOT NULL COMMENT 'patient_flag_definition.id of the flag this answer belongs to',
  `title` varchar(255) NOT NULL COMMENT 'Answer staff pick, e.g. Yes, No or Unknown; translated for display like list labels',
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT 'Order of the answers within the flag, lowest first',
  `is_default` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 for the answer preselected when staff set the flag; at most one per flag',
  `shows_badge` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 when this answer calls for a badge; the definition decides where it shows',
  `badge_style` varchar(16) NOT NULL DEFAULT '' COMMENT 'Badge color: danger, warning, info, success, primary, secondary or dark; empty when no badge',
  `action_text` varchar(255) NOT NULL DEFAULT '' COMMENT 'What staff should do, shown when hovering over the badge',
  `code` varchar(64) DEFAULT NULL COMMENT 'Code for this answer, e.g. a SNOMED CT code, used for FHIR Flag.code and decision rules; NULL when not coded',
  `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 retires the answer: kept for patients and history that use it, no longer offered',
  PRIMARY KEY (`id`),
  UNIQUE KEY `flag_definition_code` (`flag_definition_id`,`code`),
  KEY `flag_definition_seq` (`flag_definition_id`,`seq`),
  CONSTRAINT `fk_flag_option_definition` FOREIGN KEY (`flag_definition_id`) REFERENCES `patient_flag_definition` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB COMMENT='Possible answers for each patient flag, e.g. Yes, No and Unknown';
#EndIf

#IfNotTable patient_flag
CREATE TABLE `patient_flag` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Surrogate key',
  `uuid` binary(16) DEFAULT NULL COMMENT 'Identifies the flag outside OpenEMR (a later FHIR Flag resource); issued through uuid_registry',
  `pid` bigint(20) NOT NULL COMMENT 'patient_data.pid of the patient the flag is on',
  `flag_definition_id` bigint(20) NOT NULL COMMENT 'patient_flag_definition.id: which flag this is',
  `flag_option_id` bigint(20) NOT NULL COMMENT 'patient_flag_option.id: the current answer, one of the definition''s options',
  `note` text COMMENT 'Why the answer was set; required when the definition has requires_reason',
  `updated_by` bigint(20) NOT NULL COMMENT 'users.id of the user who set the current answer',
  `updated_at` datetime NOT NULL COMMENT 'When the current answer was set',
  `expires_at` datetime DEFAULT NULL COMMENT 'When the answer lapses and the flag counts as unanswered again; NULL never lapses',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uuid` (`uuid`),
  UNIQUE KEY `pid_flag_definition` (`pid`,`flag_definition_id`),
  KEY `flag_definition_id` (`flag_definition_id`),
  KEY `flag_option_id` (`flag_option_id`),
  CONSTRAINT `fk_flag_definition` FOREIGN KEY (`flag_definition_id`) REFERENCES `patient_flag_definition` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_flag_option` FOREIGN KEY (`flag_option_id`) REFERENCES `patient_flag_option` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB COMMENT='Each patient''s current answer to a patient flag; no row (or an expired one) means not answered';
#EndIf

#IfNotTable patient_flag_history
CREATE TABLE `patient_flag_history` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Surrogate key',
  `pid` bigint(20) NOT NULL COMMENT 'patient_data.pid of the patient the flag is on',
  `flag_definition_id` bigint(20) NOT NULL COMMENT 'patient_flag_definition.id: which flag changed',
  `old_option_id` bigint(20) DEFAULT NULL COMMENT 'patient_flag_option.id of the answer stored before the change, even if it had lapsed; NULL when the patient had no stored answer',
  `new_option_id` bigint(20) DEFAULT NULL COMMENT 'patient_flag_option.id of the answer after the change; NULL when the answer was cleared',
  `note` text COMMENT 'Reason given with the change',
  `changed_by` bigint(20) NOT NULL COMMENT 'users.id of the user who made or confirmed the change',
  `changed_at` datetime NOT NULL COMMENT 'When the change was made',
  `source` varchar(16) NOT NULL DEFAULT 'staff' COMMENT 'What started the change: staff, rule or questionnaire',
  `source_id` bigint(20) DEFAULT NULL COMMENT 'questionnaire_response.id when source is questionnaire; NULL otherwise',
  PRIMARY KEY (`id`),
  KEY `pid_flag_definition` (`pid`,`flag_definition_id`,`changed_at`),
  KEY `flag_definition_id` (`flag_definition_id`),
  KEY `old_option_id` (`old_option_id`),
  KEY `new_option_id` (`new_option_id`),
  CONSTRAINT `fk_flag_history_definition` FOREIGN KEY (`flag_definition_id`) REFERENCES `patient_flag_definition` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_flag_history_old_option` FOREIGN KEY (`old_option_id`) REFERENCES `patient_flag_option` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_flag_history_new_option` FOREIGN KEY (`new_option_id`) REFERENCES `patient_flag_option` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB COMMENT='Append-only record of every change to a patient flag: who, when, from what answer to what, and why';
#EndIf

-- v_database 597: the clinical task list (#15721). A task gets a due date and can wait in a work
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
#IfNotRow2D list_options list_id lists option_id task\_queue
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('lists', 'task_queue', 'Task Queues', 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task\_queue option_id front\_desk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'front_desk', 'Front Desk', 10, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task\_queue option_id nursing
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'nursing', 'Nursing', 20, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task\_queue option_id providers
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'providers', 'Providers', 30, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task\_queue option_id records
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'records', 'Medical Records', 40, 0, 1);
#EndIf

#IfNotRow2D list_options list_id task\_queue option_id billing
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('task_queue', 'billing', 'Billing', 50, 0, 1);
#EndIf

-- v_database 598: tasks that repeat, escalate and open on their own (#15721). Closing a repeating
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

-- The sweep looks for closed repeating tasks every five minutes.
#IfNotIndex task recurrence
CREATE INDEX `recurrence` ON `task` (`recurrence`, `status`);
#EndIf

-- Every user's badge poll counts the tasks they asked for, by requester or, with none, by maker.
#IfNotIndex task requester
CREATE INDEX `requester` ON `task` (`requester_uuid`, `created_by`);
#EndIf

#IfNotTable task_source
CREATE TABLE `task_source` (
  `source` varchar(31) NOT NULL COMMENT 'what OpenEMR opens tasks for: result (results waiting for review) or patient-request (what patients send for staff review)',
  `enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'whether tasks are opened for it',
  `queue` varchar(63) DEFAULT NULL COMMENT 'list_options.option_id in list task_queue: where its tasks wait when no one in particular gets them',
  `last_id` bigint(20) NOT NULL DEFAULT 0 COMMENT 'the last source row looked at; set to the newest when it is turned on, so only what arrives after gets a task',
  `prev_id` bigint(20) NOT NULL DEFAULT 0 COMMENT 'last_id as the sweep before left it: rows after it are looked at once more, for one that committed after a higher one was read',
  PRIMARY KEY (`source`)
) ENGINE=InnoDB COMMENT='The tasks OpenEMR opens on its own, set by administrators';
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`, `prev_id`) VALUES ('result', 0, 'providers', 0, 0);
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`, `prev_id`) VALUES ('patient-request', 0, 'records', 0, 0);
#EndIf

#IfMissingColumn task snoozed_until
ALTER TABLE `task` ADD `snoozed_until` datetime DEFAULT NULL COMMENT 'the task stays out of inboxes until then (snoozed); NULL: not snoozed. Kept by the task list only: not in the FHIR Task';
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
  `description` text COMMENT 'what a task made from it asks for',
  `priority` varchar(31) NOT NULL DEFAULT 'routine' COMMENT 'FHIR Task.priority code',
  `queue` varchar(63) DEFAULT NULL COMMENT 'list_options.option_id in list task_queue: where its tasks wait',
  `due_days` int(11) DEFAULT NULL COMMENT 'a task made from it is due this many days later; NULL: no due date',
  `recurrence` varchar(15) DEFAULT NULL COMMENT 'how often its tasks repeat, as task.recurrence',
  `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'whether it is offered',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='Ready-made tasks staff start from, set by administrators';
#EndIf

-- v_database 606: a monthly, quarterly or yearly task series keeps its own day of the month.
#IfMissingColumn task recurrence_day
ALTER TABLE `task` ADD COLUMN `recurrence_day` tinyint(4) DEFAULT NULL COMMENT 'the day of the month a monthly, quarterly or yearly series is due on, so it goes back to it after a shorter month; NULL: none';
#EndIf

-- v_database 607: each task note or change keeps the revision it made, and a mark as new is
-- kept apart from what the user had seen.
#IfMissingColumn task_note revision
ALTER TABLE `task_note` ADD COLUMN `revision` int(11) DEFAULT NULL COMMENT 'the task.version this note or change made, so what each user has seen of it can be told; NULL for rows from before it was kept';
#EndIf

#IfMissingColumn task_seen marked
ALTER TABLE `task_seen` ADD COLUMN `marked` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'whether the user marked the task new; version keeps what they had seen';
#EndIf

-- Outside the guard, so an upgrade stopped after the ALTER still converts the old marks (-1) when rerun.
UPDATE `task_seen` SET `marked` = 1, `version` = 0 WHERE `version` < 0;

#IfMissingColumn task_seen marks
ALTER TABLE `task_seen` ADD COLUMN `marks` int(11) NOT NULL DEFAULT 0 COMMENT 'how many times the user marked the task new; a view that read an earlier count does not clear a later mark';
#EndIf

-- v_database 608: tasks for portal messages patients send to staff, and for patient flag answers
-- that call for action or are about to lapse (#15721, #15913).
#IfMissingColumn task_source lead_days
ALTER TABLE `task_source` ADD `lead_days` int(11) DEFAULT NULL COMMENT 'patient-flag only: days before a flag answer lapses that a task to renew it opens; NULL or 0: none';
#EndIf

#IfNotRow task_source source portal-message
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`, `prev_id`) VALUES ('portal-message', 0, 'front_desk', 0, 0);
#EndIf

#IfNotRow task_source source patient-flag
INSERT INTO `task_source` (`source`, `enabled`, `queue`, `last_id`, `prev_id`, `lead_days`) VALUES ('patient-flag', 0, 'nursing', 0, 0, 14);
#EndIf

#IfNotTable task_flag_answer
CREATE TABLE `task_flag_answer` (
  `option_id` bigint(20) NOT NULL COMMENT 'patient_flag_option.id of an answer that opens a task when a patient is given it',
  PRIMARY KEY (`option_id`)
) ENGINE=InnoDB COMMENT='The patient flag answers that open a task, ticked by administrators on the Task queues page';
#EndIf

-- Registered after every task table and column it reads, so a background run can't start the sweep before them.
#IfNotRow background_services name Task\_Sweep
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES ('Task_Sweep', 'Task Escalation, Repeats and Automatic Tasks', 1, 0, '2026-01-01 00:00:00', 5, 'OpenEMR\\Task\\TaskSweep::runBackgroundService', NULL, 100);
#EndIf

-- Full-length lab identifiers and the patient account number (#16092). Historical
-- rows keep NULL here; the receiver falls back to control_id and external_id.
#IfMissingColumn procedure_order placer_order_number
ALTER TABLE `procedure_order` ADD `placer_order_number` varchar(255) DEFAULT NULL COMMENT 'OBR-2 placer order number (first component) as received from the lab';
#EndIf

#IfMissingColumn procedure_order filler_order_number
ALTER TABLE `procedure_order` ADD `filler_order_number` varchar(255) DEFAULT NULL COMMENT 'OBR-3 filler order number (first component) as received from the lab; OBR-3 is per OBR, so a lab that gives each test its own accession leaves only the first here';
#EndIf

#IfMissingColumn procedure_order patient_account_number
ALTER TABLE `procedure_order` ADD `patient_account_number` varchar(255) DEFAULT NULL COMMENT 'PID-18 patient account number (first component), or the PV1-19 visit number on a results-only feed when PID-18 is empty';
#EndIf

#IfNotTable upgrade_lock
CREATE TABLE `upgrade_lock` (
  `id` tinyint(4) NOT NULL DEFAULT 1 COMMENT 'always 1: the table holds one row while an upgrade runs',
  `connection_id` bigint(20) unsigned NOT NULL COMMENT 'CONNECTION_ID() of the database connection the running upgrade uses',
  `holder` varchar(64) NOT NULL COMMENT 'the page or command running the upgrade',
  `acquired_at` datetime NOT NULL COMMENT 'when the upgrade took the lock, in UTC',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='Held by the running upgrade, so a second run for the site does not start';
#EndIf

-- The CMS ICD-10 order files are fixed width and end each line with CRLF. Before
-- #15254, icd_import() stored every field with its padding and line ending, which
-- also formatted 3-character codes such as I10 as "I10." (#15222). Clean the rows
-- loaded before that fix. Safe to run again: clean rows are left as they are.
#IfTable icd10_dx_order_code
UPDATE `icd10_dx_order_code` SET
  `dx_code` = RTRIM(`dx_code`),
  `formatted_dx_code` = RTRIM(`formatted_dx_code`),
  `short_desc` = RTRIM(`short_desc`),
  `long_desc` = RTRIM(TRIM(TRAILING '\r' FROM TRIM(TRAILING '\n' FROM `long_desc`)));
UPDATE `icd10_dx_order_code` SET `formatted_dx_code` = `dx_code` WHERE CHAR_LENGTH(`dx_code`) = 3 AND `formatted_dx_code` = CONCAT(`dx_code`, '.');
#EndIf

#IfTable icd10_pcs_order_code
UPDATE `icd10_pcs_order_code` SET
  `pcs_code` = RTRIM(`pcs_code`),
  `short_desc` = RTRIM(`short_desc`),
  `long_desc` = RTRIM(TRIM(TRAILING '\r' FROM TRIM(TRAILING '\n' FROM `long_desc`)));
#EndIf

-- Custom ICD-10 entries in `codes` (fee, active flag) saved from that list carry "I10."
-- and stop joining to the cleaned formatted_dx_code, which drops their fee and shows
-- inactive codes again. Undot them too, unless an "I10" row with the same modifier
-- already exists, or another "I10." row with that modifier would become its twin.
-- Safe to run again: undotted rows no longer match.
#IfRow code_types ct_key ICD10
UPDATE `codes` AS `dotted`
  LEFT JOIN `codes` AS `undotted` ON `undotted`.`code_type` = `dotted`.`code_type`
    AND `undotted`.`code` = LEFT(`dotted`.`code`, 3)
    AND `undotted`.`modifier` = `dotted`.`modifier`
  LEFT JOIN `codes` AS `twin` ON `twin`.`code_type` = `dotted`.`code_type`
    AND LEFT(`twin`.`code`, 3) = LEFT(`dotted`.`code`, 3)
    AND RTRIM(`twin`.`code`) LIKE '___.'
    AND `twin`.`modifier` = `dotted`.`modifier`
    AND `twin`.`id` <> `dotted`.`id`
  SET `dotted`.`code` = LEFT(`dotted`.`code`, 3)
  WHERE `dotted`.`code_type` = (SELECT `ct_id` FROM `code_types` WHERE `ct_key` = 'ICD10')
    AND RTRIM(`dotted`.`code`) LIKE '___.'
    AND `undotted`.`id` IS NULL
    AND `twin`.`id` IS NULL;
#EndIf

-- v_database 603: OIDC sign-in. Link local users to external identities, and list OIDC tokens
-- revoked before they expire. Unique keys and lookups use SHA-256 hashes of
-- the whole values, which compare bytes; the text columns' collation ignores case.
#IfNotTable oidc_external_identity
CREATE TABLE `oidc_external_identity` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'Surrogate id of the link',
  `user_id` bigint(20) NOT NULL COMMENT 'users.id of the local user the identity signs in as',
  `issuer` varchar(512) NOT NULL COMMENT 'iss claim: the identity provider',
  `external_id` varchar(512) NOT NULL COMMENT 'sub claim: the user at the identity provider',
  `issuer_sha256` binary(32) GENERATED ALWAYS AS (UNHEX(SHA2(`issuer`, 256))) STORED COMMENT 'SHA-256 of issuer, so lookups and the unique key compare whole values byte for byte',
  `external_id_sha256` binary(32) GENERATED ALWAYS AS (UNHEX(SHA2(`external_id`, 256))) STORED COMMENT 'SHA-256 of external_id, so lookups and the unique key compare whole values byte for byte',
  `email` varchar(255) DEFAULT NULL COMMENT 'email claim when the link was made, for reference only',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'when the link was made',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'when the link last changed',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_issuer_external_id_hash` (`issuer_sha256`, `external_id_sha256`),
  UNIQUE KEY `uq_user_id` (`user_id`)
) ENGINE=InnoDB COMMENT='Links a local user to one external OIDC identity (issuer and subject)';
#EndIf

#IfNotTable oidc_token_revocation
CREATE TABLE `oidc_token_revocation` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'Surrogate id of the revocation',
  `jti` varchar(512) NOT NULL COMMENT 'Revocation key of the token: its jti claim, or a key derived from iss, sub and iat',
  `jti_sha256` binary(32) GENERATED ALWAYS AS (UNHEX(SHA2(`jti`, 256))) STORED COMMENT 'SHA-256 of jti, so lookups and the unique key compare whole values byte for byte',
  `revoked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'when the token was revoked',
  `token_expiry` datetime NOT NULL COMMENT 'when the token expires; the row is not needed after it',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_jti_hash` (`jti_sha256`)
) ENGINE=InnoDB COMMENT='OIDC tokens revoked before they expire';
#EndIf

-- v_database 604: Follow-up interval of an appointment: free text typed in the appointment dialog.
#IfMissingColumn openemr_postcalendar_events pc_followup_interval
ALTER TABLE `openemr_postcalendar_events` ADD `pc_followup_interval` varchar(64) DEFAULT NULL COMMENT 'Follow-up interval of this appointment, as typed (such as 4 wks)';
#EndIf

-- v_database 604: the Appointment Follow-ups list, which the dialog's Follow-up field offers;
-- each option on its own, so an upgrade stopped part way adds the rest when run again.
#IfNotRow2D list_options list_id lists option_id appt\_followup\_intervals
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('lists', 'appt_followup_intervals', 'Appointment Follow-ups', 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 1\_wk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '1_wk', '1 wk', 10, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 2\_wk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '2_wk', '2 wk', 20, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 3\_wk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '3_wk', '3 wk', 30, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 4\_wk
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '4_wk', '4 wk', 40, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 2\_mo
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '2_mo', '2 mo', 50, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 3\_mo
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '3_mo', '3 mo', 60, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 6\_mo
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '6_mo', '6 mo', 70, 0, 1);
#EndIf

#IfNotRow2D list_options list_id appt\_followup\_intervals option_id 1\_year
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('appt_followup_intervals', '1_year', '1 year', 80, 0, 1);
#EndIf

-- v_database 605: an administrator can require a new password at next sign-in.
#IfMissingColumn users_secure force_new_password
ALTER TABLE `users_secure` ADD `force_new_password` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'When 1, an administrator requires this user to choose a new password at next sign-in';
#EndIf

-- v_database 609: revoking all of an API client's tokens stops token requests already in flight.
#IfMissingColumn oauth_clients token_version
ALTER TABLE `oauth_clients` ADD `token_version` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Raised when all of this client''s tokens are revoked, so a token request already in flight can''t save new ones';
#EndIf

#IfMissingColumn users user_token_version
ALTER TABLE `users` ADD `user_token_version` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Raised when all of this user''s tokens are revoked, so a token request already in flight can''t save new ones';
#EndIf

#IfNotIndex api_token api_token_usr_client_idx
CREATE INDEX `api_token_usr_client_idx` ON `api_token` (`client_id`, `user_id`);
#EndIf

#IfNotIndex api_token api_token_user_idx
CREATE INDEX `api_token_user_idx` ON `api_token` (`user_id`);
#EndIf

#IfNotIndex api_refresh_token api_refresh_token_user_idx
CREATE INDEX `api_refresh_token_user_idx` ON `api_refresh_token` (`user_id`);
#EndIf

-- v_database 610: the CCR import module is gone. Its row in modules goes last, and only once nothing
-- refers to it, so running the upgrade again finishes a cleanup that stopped or failed part way.
-- CCR and CCD imports that still wait for review keep their audit_master rows (types 11 and 13). The import
-- screen lists their documents.
#IfRow modules mod_name Ccr
DELETE FROM `module_acl_group_settings` WHERE `module_id` IN (SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Ccr');
DELETE FROM `module_acl_user_settings` WHERE `module_id` IN (SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Ccr');
DELETE FROM `module_acl_sections` WHERE `module_id` IN (SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Ccr');
DELETE FROM `modules_hooks_settings` WHERE `mod_id` IN (SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Ccr');
DELETE FROM `modules_settings` WHERE `mod_id` IN (SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Ccr');
DELETE FROM `modules` WHERE `mod_name` = 'Ccr'
  AND NOT EXISTS (SELECT 1 FROM `module_acl_group_settings` AS `g` WHERE `g`.`module_id` = `modules`.`mod_id`)
  AND NOT EXISTS (SELECT 1 FROM `module_acl_user_settings` AS `u` WHERE `u`.`module_id` = `modules`.`mod_id`)
  AND NOT EXISTS (SELECT 1 FROM `module_acl_sections` AS `s` WHERE `s`.`module_id` = `modules`.`mod_id`)
  AND NOT EXISTS (SELECT 1 FROM `modules_hooks_settings` AS `h` WHERE `h`.`mod_id` = `modules`.`mod_id`)
  AND NOT EXISTS (SELECT 1 FROM `modules_settings` AS `m` WHERE `m`.`mod_id` = `modules`.`mod_id`);
#EndIf

-- v_database 611: keep existing sites opted out of Address Book NPI enforcement on upgrade.
-- A site that already has a value keeps it.
#IfNotRow globals gl_name addrbook_require_npi
INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`)
SELECT 'addrbook_require_npi', 0, '0' FROM DUAL
WHERE EXISTS (SELECT 1 FROM `globals` WHERE `gl_name` = 'language_default');
#EndIf

-- v_database 613: Eye Form drawing, refraction, dotphrases, and practice display settings.
#IfNotTable form_eye_dotphrases
CREATE TABLE `form_eye_dotphrases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `phrase_key` varchar(128) NOT NULL,
  `name` varchar(128) NOT NULL,
  `owner_uid` int(11) NOT NULL,
  `visibility` enum('private','shared') NOT NULL DEFAULT 'private',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `content_type` enum('text','object') NOT NULL DEFAULT 'text',
  `content` text NOT NULL,
  `zones` varchar(64) NOT NULL DEFAULT '',
  `improvement_of` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `owner_uid` (`owner_uid`),
  KEY `phrase_key` (`phrase_key`),
  KEY `visible` (`visibility`,`active`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable form_eye_mag_drawing_overlays
CREATE TABLE `form_eye_mag_drawing_overlays` (
  `form_id` bigint(20) NOT NULL,
  `pid` bigint(20) NOT NULL,
  `zone` varchar(24) NOT NULL,
  `overlay_json` longtext NOT NULL,
  `background_key` varchar(32) NOT NULL DEFAULT '',
  `raster_base` longblob DEFAULT NULL,
  `raster_legacy` tinyint(1) NOT NULL DEFAULT 0,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`form_id`,`zone`),
  KEY `pid` (`pid`)
) ENGINE=InnoDB;
#EndIf

#IfMissingColumn form_eye_mag_drawing_overlays raster_base
ALTER TABLE `form_eye_mag_drawing_overlays` ADD `raster_base` longblob DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_mag_drawing_overlays raster_legacy
ALTER TABLE `form_eye_mag_drawing_overlays` ADD `raster_legacy` tinyint(1) NOT NULL DEFAULT 0;
#EndIf

#IfNotTable form_eye_mag_materials
CREATE TABLE `form_eye_mag_materials` (
  `form_id` bigint(20) NOT NULL,
  `pid` bigint(20) NOT NULL,
  `content` longtext NOT NULL,
  `include_text` tinyint(1) NOT NULL DEFAULT 0,
  `handout_document_id` bigint(20) DEFAULT NULL,
  `handout_document_ids` longtext DEFAULT NULL COMMENT 'JSON list; NULL keeps the legacy single selection, [] means none',
  `report_document_ids` longtext DEFAULT NULL COMMENT 'JSON list of encounter documents selected for the Eye report',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`form_id`)
) ENGINE=InnoDB;
#EndIf

-- Installs that already have an early form_eye_mag_materials (created lazily before these
-- columns existed) get them added individually.
#IfMissingColumn form_eye_mag_materials include_text
ALTER TABLE `form_eye_mag_materials` ADD `include_text` tinyint(1) NOT NULL DEFAULT 0;
#EndIf

#IfMissingColumn form_eye_mag_materials handout_document_id
ALTER TABLE `form_eye_mag_materials` ADD `handout_document_id` bigint(20) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_mag_materials handout_document_ids
ALTER TABLE `form_eye_mag_materials` ADD `handout_document_ids` longtext DEFAULT NULL COMMENT 'JSON list; NULL keeps the legacy single selection, [] means none';
#EndIf

#IfMissingColumn form_eye_mag_materials report_document_ids
ALTER TABLE `form_eye_mag_materials` ADD `report_document_ids` longtext DEFAULT NULL COMMENT 'JSON list of encounter documents selected for the Eye report';
#EndIf

-- Visual fields: record when confrontation testing could not be performed.
#IfMissingColumn form_eye_vitals VF_UNABLE
ALTER TABLE `form_eye_vitals` ADD `VF_UNABLE` tinyint(1) NOT NULL DEFAULT 0;
#EndIf

-- Neuro: drawing, stereopsis and primary-position SPCT. STEREOPSIS (legacy) is untouched.
#IfMissingColumn form_eye_neuro MOTILITY_RRSO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_RRSO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_RLSO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_RLSO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_RRIO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_RRIO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_RLIO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_RLIO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_LRSO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_LRSO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_LLSO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_LLSO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_LRIO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_LRIO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf
#IfMissingColumn form_eye_neuro MOTILITY_LLIO_OVER
ALTER TABLE `form_eye_neuro` ADD `MOTILITY_LLIO_OVER` tinyint(1) NOT NULL DEFAULT 0;
#EndIf

#IfMissingColumn form_eye_neuro NEURO_DRAWING_JSON
ALTER TABLE `form_eye_neuro` ADD `NEURO_DRAWING_JSON` longtext DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_neuro STEREO_FLY
ALTER TABLE `form_eye_neuro` ADD `STEREO_FLY` varchar(3) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_neuro STEREO_ANIMALS
ALTER TABLE `form_eye_neuro` ADD `STEREO_ANIMALS` varchar(5) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_neuro STEREO_CIRCLES
ALTER TABLE `form_eye_neuro` ADD `STEREO_CIRCLES` varchar(5) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_neuro STEREO_FIXATION_PREF
ALTER TABLE `form_eye_neuro` ADD `STEREO_FIXATION_PREF` varchar(3) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_neuro SPCT_SCDIST
ALTER TABLE `form_eye_neuro` ADD `SPCT_SCDIST` text;
#EndIf

#IfMissingColumn form_eye_neuro SPCT_CCDIST
ALTER TABLE `form_eye_neuro` ADD `SPCT_CCDIST` text;
#EndIf

#IfMissingColumn form_eye_neuro SPCT_SCNEAR
ALTER TABLE `form_eye_neuro` ADD `SPCT_SCNEAR` text;
#EndIf

#IfMissingColumn form_eye_neuro SPCT_CCNEAR
ALTER TABLE `form_eye_neuro` ADD `SPCT_CCNEAR` text;
#EndIf

#IfMissingColumn form_eye_neuro CPT_92060_SELECTED
ALTER TABLE `form_eye_neuro` ADD `CPT_92060_SELECTED` tinyint(1) DEFAULT NULL COMMENT 'NULL uses the automatic suggestion; 0 or 1 records the clinician choice';
#EndIf

#IfMissingColumn form_eye_neuro CPT_92060_REMOVED_IDS
ALTER TABLE `form_eye_neuro` ADD `CPT_92060_REMOVED_IDS` text DEFAULT NULL COMMENT 'Unbilled charge rows disabled by this form selection';
#EndIf

-- Prism and pupillary distance (Spectacle Rx / refraction / biometrics).
#IfMissingColumn form_eye_mag_wearing ODPRISM
ALTER TABLE `form_eye_mag_wearing` ADD `ODPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_mag_wearing OSPRISM
ALTER TABLE `form_eye_mag_wearing` ADD `OSPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_mag_dispense ODPRISM
ALTER TABLE `form_eye_mag_dispense` ADD `ODPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_mag_dispense OSPRISM
ALTER TABLE `form_eye_mag_dispense` ADD `OSPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_refraction CRODPRISM
ALTER TABLE `form_eye_refraction` ADD `CRODPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_refraction CROSPRISM
ALTER TABLE `form_eye_refraction` ADD `CROSPRISM` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn form_eye_refraction CTLBRANDOS
ALTER TABLE `form_eye_refraction` ADD `CTLBRANDOS` varchar(50) DEFAULT NULL;
#EndIf

#IfMissingColumn form_eye_biometrics BPDD
ALTER TABLE `form_eye_biometrics` ADD `BPDD` varchar(20) NOT NULL DEFAULT '';
#EndIf

-- Eye Form: retinal photos (Fundus, Optic Disc) were incorrectly categorized
-- under POSTSEG instead of RETINA, causing them to appear in the wrong section.
UPDATE `categories` SET `value` = 'RETINA' WHERE `name` IN ('Fundus - Eye', 'Optic Disc - Eye') AND `value` = 'POSTSEG';

-- Eye Form: add a "Glasses Rx" document category for dispensed prescriptions.
-- Resolve parents by name and allocate the id from MAX(id)+1: category ids are
-- not fixed across installs (fresh installs sequence differently from upgraded
-- ones), so a hardcoded id collides or points at an unrelated category.
SET @glasses_rx_parent_id = (SELECT `id` FROM `categories` WHERE `name` = 'Encounters - Eye');
SET @glasses_rx_imaging_id = (SELECT `id` FROM `categories` WHERE `name` = 'Imaging - Eye');
-- Move from Imaging - Eye to Encounters - Eye if it was previously created there.
-- Keep the row id (existing document links point at it) and move the whole
-- subtree in the nested set: close the gap at the old location, open one at
-- the new parent's right edge, then shift the subtree by the difference.
-- Every comparison against the NULL bounds is a no-op when the category is
-- not currently under Imaging - Eye.
SET @glasses_rx_lft = (SELECT `lft` FROM `categories` WHERE `name` = 'Glasses Rx - Eye' AND `parent` = @glasses_rx_imaging_id ORDER BY `id` LIMIT 1);
SET @glasses_rx_rght = (SELECT `rght` FROM `categories` WHERE `name` = 'Glasses Rx - Eye' AND `parent` = @glasses_rx_imaging_id ORDER BY `id` LIMIT 1);
SET @glasses_rx_width = @glasses_rx_rght - @glasses_rx_lft + 1;
UPDATE `categories` SET `lft` = `lft` - @glasses_rx_width WHERE `lft` > @glasses_rx_rght AND @glasses_rx_lft IS NOT NULL;
UPDATE `categories` SET `rght` = `rght` - @glasses_rx_width WHERE `rght` > @glasses_rx_rght AND @glasses_rx_lft IS NOT NULL;
SET @glasses_rx_new_rght = (SELECT `rght` FROM `categories` WHERE `id` = @glasses_rx_parent_id);
UPDATE `categories` SET `lft` = `lft` + @glasses_rx_width WHERE `lft` >= @glasses_rx_new_rght AND @glasses_rx_lft IS NOT NULL;
UPDATE `categories` SET `rght` = `rght` + @glasses_rx_width WHERE `rght` >= @glasses_rx_new_rght AND @glasses_rx_lft IS NOT NULL;
SET @glasses_rx_shift = @glasses_rx_new_rght - (SELECT `lft` FROM `categories` WHERE `name` = 'Glasses Rx - Eye' ORDER BY `id` LIMIT 1);
UPDATE `categories` SET `parent` = @glasses_rx_parent_id, `value` = 'RX',
  `lft` = `lft` + @glasses_rx_shift, `rght` = `rght` + @glasses_rx_shift
  WHERE `name` = 'Glasses Rx - Eye' AND `parent` = @glasses_rx_imaging_id;
-- If it doesn't exist yet, insert it as the last child of Encounters - Eye,
-- shifting the nested set open at the parent's right edge.
#IfNotRow categories name Glasses Rx - Eye
SET @glasses_rx_parent_rght = (SELECT `rght` FROM `categories` WHERE `name` = 'Encounters - Eye');
UPDATE `categories` SET `rght` = `rght` + 2 WHERE `rght` >= @glasses_rx_parent_rght;
UPDATE `categories` SET `lft` = `lft` + 2 WHERE `lft` >= @glasses_rx_parent_rght;
INSERT INTO `categories` (`id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`)
  SELECT (SELECT MAX(`id`) FROM `categories`) + 1, 'Glasses Rx - Eye', 'RX', @glasses_rx_parent_id, @glasses_rx_parent_rght, @glasses_rx_parent_rght + 1, 'patients|docs';
DELETE FROM `categories_seq`;
INSERT INTO `categories_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `categories`;
#EndIf

#IfMissingColumn form_eye_postseg NEO10
ALTER TABLE `form_eye_postseg` ADD COLUMN `NEO10` varchar(25) NOT NULL DEFAULT '';
#EndIf

-- Eye Form: Over Refraction (OR) columns attached to each wearing Rx row.
#IfMissingColumn form_eye_mag_wearing ORODSPH
ALTER TABLE `form_eye_mag_wearing`
  ADD COLUMN `ORODSPH` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODCYL` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODAXIS` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODADD` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODMIDADD` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODPRISM` varchar(255) NOT NULL DEFAULT '',
  ADD COLUMN `ORODVA` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORODNEARVA` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSSPH` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSCYL` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSAXIS` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSADD` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSMIDADD` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSPRISM` varchar(255) NOT NULL DEFAULT '',
  ADD COLUMN `OROSVA` varchar(10) DEFAULT NULL,
  ADD COLUMN `OROSNEARVA` varchar(10) DEFAULT NULL,
  ADD COLUMN `ORCOMMENTS` text;
#EndIf

-- Dilation medication list. One guard per row so a partially seeded list is repaired
-- without overwriting a practice's customized display names.
#IfNotRow2D list_options list_id lists option_id Eye_Dilation_Meds
INSERT INTO list_options (list_id, option_id, title, seq, is_default, activity) VALUES ('lists', 'Eye_Dilation_Meds', 'Eye Dilation Medications', 0, 1, 0);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id CYCLOMYDRIL
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'CYCLOMYDRIL', 'CycloMydril', 10, 'Cyclomydril', 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id TROPICAMIDE
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'TROPICAMIDE', 'Tropic 1%', 20, 'Tropicamide 1%', 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id NEO25
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'NEO25', 'Neo 2.5%', 30, 'Neosynephrine 2.5%', 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id NEO10
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'NEO10', 'Neo 10%', 40, 'Neosynephrine 10%', 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id CYCLOGYL
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'CYCLOGYL', 'Cyclo 1%', 50, 'Cyclopentolate 1%', 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Dilation_Meds option_id ATROPINE
INSERT INTO list_options (list_id, option_id, title, seq, notes, activity) VALUES ('Eye_Dilation_Meds', 'ATROPINE', 'Atropine 1%', 60, 'Atropine 1%', 1);
#EndIf

-- Practice display defaults; preserve existing customization.
#IfNotRow2D list_options list_id lists option_id Eye_IOP_Methods
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('lists', 'Eye_IOP_Methods', 'Eye IOP Measurement Types', 0, '', 1, 0);
#EndIf
#IfNotRow2D list_options list_id Eye_IOP_Methods option_id AP
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_IOP_Methods', 'AP', 'AP', 10, 'Applanation', 0, 1);
#EndIf
#IfNotRow2D list_options list_id Eye_IOP_Methods option_id TPN
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_IOP_Methods', 'TPN', 'TP', 20, 'Tonopen or other handheld tonometer', 0, 1);
#EndIf
#IfNotRow2D list_options list_id Eye_IOP_Methods option_id FT
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_IOP_Methods', 'FT', 'FT', 30, 'Finger tension', 0, 1);
#EndIf
#IfNotRow2D list_options list_id Eye_IOP_Methods option_id POST
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_IOP_Methods', 'POST', 'Dil', 40, 'Dilated IOP', 0, 1);
#EndIf
#IfNotRow2D list_options list_id lists option_id Eye_Motility_Display
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('lists', 'Eye_Motility_Display', 'Eye Motility Display', 0, '', 1, 0);
#EndIf
#IfNotRow2D list_options list_id Eye_Motility_Display option_id X
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_Motility_Display', 'X', 'X', 10, 'Eight-position spoke chart', 1, 1);
#EndIf
#IfNotRow2D list_options list_id Eye_Motility_Display option_id H
INSERT INTO list_options (list_id, option_id, title, seq, notes, is_default, activity) VALUES ('Eye_Motility_Display', 'H', 'H', 20, 'Six cardinal positions', 0, 1);
#EndIf
