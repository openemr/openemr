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

-- Retired with patient tabs: a patient always opens in a patient tab in the one
-- OpenEMR window, and reloading that window always asks first.
#IfRow globals gl_name gbl_pt_open_new_window
DELETE FROM `globals` WHERE `gl_name` = 'gbl_pt_open_new_window';
#EndIf

#IfRow globals gl_name gbl_pt_list_new_window
DELETE FROM `globals` WHERE `gl_name` = 'gbl_pt_list_new_window';
#EndIf

#IfRow globals gl_name prevent_browser_refresh
DELETE FROM `globals` WHERE `gl_name` = 'prevent_browser_refresh';
#EndIf

#IfRow user_settings setting_label global:gbl_pt_open_new_window
DELETE FROM `user_settings` WHERE `setting_label` = 'global:gbl_pt_open_new_window';
#EndIf

#IfRow user_settings setting_label global:gbl_pt_list_new_window
DELETE FROM `user_settings` WHERE `setting_label` = 'global:gbl_pt_list_new_window';
#EndIf

#IfRow user_settings setting_label /interface/patient_tracker/patient_tracker.php.setting_new_tab
DELETE FROM `user_settings` WHERE `setting_label` = '/interface/patient_tracker/patient_tracker.php.setting_new_tab';
#EndIf

#IfRow user_settings setting_label /interface/patient_tracker/patient_tracker.php.setting_new_window
DELETE FROM `user_settings` WHERE `setting_label` = '/interface/patient_tracker/patient_tracker.php.setting_new_window';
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
