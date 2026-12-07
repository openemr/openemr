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
#IfNotIndex form_encounter encounter
CREATE INDEX `encounter` ON `form_encounter` (`encounter`);
#EndIf

#IfNotIndex issue_encounter encounter
CREATE INDEX `encounter` ON `issue_encounter` (`encounter`);
#EndIf

#IfNotIndex issue_encounter list_id
CREATE INDEX `list_id` ON `issue_encounter` (`list_id`);
#EndIf

#IfNotIndex form_questionnaire_assessments response_id
CREATE INDEX `response_id` ON `form_questionnaire_assessments` (`response_id`(64));
#EndIf

-- Drug sales are read by patient and encounter (balances, checkout, the encounters report),
-- often once per encounter row, and without this each read scans the whole table.
#IfNotIndex drug_sales pid_encounter
CREATE INDEX `pid_encounter` ON `drug_sales` (`pid`, `encounter`);
#EndIf

-- No desire to become pregnant was seeded with the code for Ambivalent (454391000124108).
-- 454401000124105 is No desire to become pregnant (finding).
#IfRow3D list_options list_id pregnancy_intent option_id no_desire codes SNOMED-CT:454391000124108
UPDATE `list_options` SET `codes` = 'SNOMED-CT:454401000124105' WHERE `list_id` = 'pregnancy_intent' AND `option_id` = 'no_desire';
#EndIf

-- FHIR ServiceRequest referrals (D8 of #13266): a uuid for each transaction, so the Transactions screen's referrals have a FHIR id.
#IfMissingColumn transactions uuid
ALTER TABLE `transactions` ADD `uuid` binary(16) DEFAULT NULL AFTER `id`, ADD UNIQUE KEY `uuid` (`uuid`);
#EndIf

-- FHIR Task inputs and outputs (part 3 of #14521): the system Task.code is from, what the work needs, and what it produced.
-- Codes written before the system was kept were all task-code's, except the questionnaire task's.
#IfMissingColumn task code_system
ALTER TABLE `task` MODIFY COLUMN `code` varchar(63) DEFAULT NULL COMMENT 'FHIR Task.code: the code',
  ADD COLUMN `code_system` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.code: its system, such as http://hl7.org/fhir/CodeSystem/task-code' AFTER `code`;
UPDATE `task` SET `code_system` = 'http://hl7.org/fhir/uv/sdc/CodeSystem/temp' WHERE `code` = 'complete-questionnaire';
UPDATE `task` SET `code_system` = 'http://hl7.org/fhir/CodeSystem/task-code' WHERE `code` IS NOT NULL AND `code_system` IS NULL;
#EndIf

#IfNotTable task_input
CREATE TABLE `task_input` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `task_id` bigint(20) NOT NULL COMMENT 'task.id',
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT 'position in Task.input',
  `type_system` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.input.type: coding system',
  `type_code` varchar(63) DEFAULT NULL COMMENT 'FHIR Task.input.type: coding code',
  `type_display` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.input.type: coding display',
  `type_text` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.input.type: text',
  `value_element` varchar(31) NOT NULL COMMENT 'which value[x] it is: valueReference, valueCanonical, valueUrl, valueString, valueMarkdown or valueCodeableConcept',
  `value_type` varchar(63) DEFAULT NULL COMMENT 'valueReference: resource type',
  `value_uuid` binary(16) DEFAULT NULL COMMENT 'valueReference: resource id',
  `value_system` varchar(255) DEFAULT NULL COMMENT 'valueCodeableConcept: coding system',
  `value_code` varchar(63) DEFAULT NULL COMMENT 'valueCodeableConcept: coding code',
  `value_display` varchar(255) DEFAULT NULL COMMENT 'valueReference: its display; valueCodeableConcept: the display of its coding',
  `value_text` text COMMENT 'the canonical, url, string or markdown; valueCodeableConcept: its text',
  PRIMARY KEY (`id`),
  KEY `task_id` (`task_id`, `seq`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable task_output
CREATE TABLE `task_output` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `task_id` bigint(20) NOT NULL COMMENT 'task.id',
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT 'position in Task.output',
  `type_system` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.output.type: coding system',
  `type_code` varchar(63) DEFAULT NULL COMMENT 'FHIR Task.output.type: coding code',
  `type_display` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.output.type: coding display',
  `type_text` varchar(255) DEFAULT NULL COMMENT 'FHIR Task.output.type: text',
  `value_element` varchar(31) NOT NULL COMMENT 'which value[x] it is: valueReference, valueCanonical, valueUrl, valueString, valueMarkdown or valueCodeableConcept',
  `value_type` varchar(63) DEFAULT NULL COMMENT 'valueReference: resource type',
  `value_uuid` binary(16) DEFAULT NULL COMMENT 'valueReference: resource id',
  `value_system` varchar(255) DEFAULT NULL COMMENT 'valueCodeableConcept: coding system',
  `value_code` varchar(63) DEFAULT NULL COMMENT 'valueCodeableConcept: coding code',
  `value_display` varchar(255) DEFAULT NULL COMMENT 'valueReference: its display; valueCodeableConcept: the display of its coding',
  `value_text` text COMMENT 'the canonical, url, string or markdown; valueCodeableConcept: its text',
  PRIMARY KEY (`id`),
  KEY `task_id` (`task_id`, `seq`)
) ENGINE=InnoDB;
#EndIf

-- Appointments by patient compare pc_pid with text. A pc_pid of digits stored another way (05 from a
-- REST URL, or with spaces) is written as the plain number, which the text comparison matches as the
-- numeric one did. It runs on every upgrade, since a site may have added its own pc_pid index; once the
-- rows are plain it changes nothing.
#IfTable openemr_postcalendar_events
UPDATE `openemr_postcalendar_events` SET `pc_pid` = CAST(TRIM(`pc_pid`) AS UNSIGNED) WHERE TRIM(`pc_pid`) REGEXP '^[0-9]+$' AND `pc_pid` NOT REGEXP '^(0|[1-9][0-9]*)$';
#EndIf

-- Appointments by patient filter pc_pid (a varchar, compared with text); the daily summary
-- report's payments are filtered by billing.date. Both read the whole table without an index.
#IfNotIndex openemr_postcalendar_events pc_pid
CREATE INDEX `pc_pid` ON `openemr_postcalendar_events` (`pc_pid`);
#EndIf

#IfNotIndex billing date
CREATE INDEX `date` ON `billing` (`date`);
#EndIf

-- Patient review queue: patient-submitted data (portal profile changes, online payments,
-- documents, and patient-app FHIR writes) held for staff review. One row per submission, a single status column, an
-- append-only history, and sensitive data kept apart from the payload. Replaces the
-- onsite_portal_activity workflow, which is migrated onto these tables separately.
#IfNotTable patient_review_request
CREATE TABLE `patient_review_request` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `uuid` binary(16) NOT NULL,
  `pid` bigint(20) NOT NULL COMMENT 'pid from patient_data table',
  `type` varchar(32) NOT NULL COMMENT 'profile, payment, document, invoice, fhir-write',
  `resource_type` varchar(64) DEFAULT NULL COMMENT 'FHIR resource type when type is fhir-write, e.g. Condition; NULL otherwise',
  `source` varchar(16) NOT NULL DEFAULT 'portal' COMMENT 'portal or api',
  `client_id` varchar(80) DEFAULT NULL COMMENT 'oauth_clients.client_id when source is api',
  `status` varchar(24) NOT NULL DEFAULT 'pending' COMMENT 'pending, awaiting_payment, approved, denied, cancelled, completed',
  `summary` varchar(255) NOT NULL DEFAULT '' COMMENT 'Staff-facing description of the request',
  `payload` longtext COMMENT 'The submitted data',
  `payload_format` varchar(16) NOT NULL DEFAULT 'json' COMMENT 'json; php-serialized or text only for rows migrated from onsite_portal_activity',
  `target_table` varchar(64) DEFAULT NULL COMMENT 'Table the request applies to, when known',
  `target_id` varchar(64) DEFAULT NULL COMMENT 'Row id or uuid in target_table',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `reviewed_by` bigint(20) DEFAULT NULL COMMENT 'users.id of the staff user who decided the request',
  `reviewed_at` datetime DEFAULT NULL,
  `review_note` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uuid` (`uuid`),
  KEY `status_type` (`status`,`type`),
  KEY `pid_type_status` (`pid`,`type`,`status`),
  KEY `created_at` (`created_at`)
) ENGINE=InnoDB COMMENT='Patient-submitted data awaiting staff review; one row per submission';
#EndIf

#IfNotTable patient_review_event
CREATE TABLE `patient_review_event` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `request_id` bigint(20) NOT NULL COMMENT 'patient_review_request.id',
  `from_status` varchar(24) DEFAULT NULL COMMENT 'NULL for the event that created the request',
  `to_status` varchar(24) NOT NULL,
  `actor_type` varchar(16) NOT NULL COMMENT 'patient, user or system',
  `actor_id` bigint(20) DEFAULT NULL COMMENT 'pid for a patient, users.id for a user',
  `created_at` datetime NOT NULL,
  `note` text,
  PRIMARY KEY (`id`),
  KEY `request_id` (`request_id`)
) ENGINE=InnoDB COMMENT='Append-only history of patient_review_request state changes';
#EndIf

#IfNotTable patient_review_secret
CREATE TABLE `patient_review_secret` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `request_id` bigint(20) NOT NULL COMMENT 'patient_review_request.id',
  `kind` varchar(32) NOT NULL COMMENT 'payment-card',
  `ciphertext` longtext NOT NULL COMMENT 'Encrypted per the database_encryption setting; deleted when the request is no longer open',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_kind` (`request_id`,`kind`)
) ENGINE=InnoDB COMMENT='Sensitive data held only while a patient_review_request is open';
#EndIf

-- Copy the patient portal's review workflow out of onsite_portal_activity into the review queue.
-- legacy_activity_id records which legacy row each request came from, so the copy runs once
-- per row however often the upgrade is run. onsite_portal_activity itself is left in place and
-- dropped in a later release.
#IfMissingColumn patient_review_request legacy_activity_id
ALTER TABLE `patient_review_request`
  ADD COLUMN `legacy_activity_id` bigint(20) DEFAULT NULL COMMENT 'onsite_portal_activity.id this request was migrated from',
  ADD UNIQUE KEY `legacy_activity_id` (`legacy_activity_id`);
#EndIf

#IfPatientReviewMigrationNeeded
#EndIf

-- Phone reminders log with type 'Phone', which the enum never allowed, so MySQL stored ''.
#IfNotColumnType notification_log type enum('SMS','Email','Phone')
ALTER TABLE `notification_log` MODIFY `type` enum('SMS','Email','Phone') NOT NULL;
#EndIf

-- Relabel those rows. An empty type alone is not proof: under a binary collation the faxsms
-- writer's 'EMAIL' is stored as '' too. Email rows always carry 'sender|||subject' in
-- smsgateway_info, and phone rows carry the gateway URL, so skip rows containing '|||'.
-- Unguarded so a rerun still relabels if a previous run stopped after the ALTER.
UPDATE `notification_log` SET `type` = 'Phone' WHERE `type` = '' AND `smsgateway_info` NOT LIKE '%|||%';

-- Relabel the email rows skipped above. Before 8.6.0 the faxsms writer logged 'EMAIL', which a
-- binary collation stores as ''. Only email rows carry 'sender|||subject' in smsgateway_info.
UPDATE `notification_log` SET `type` = 'Email' WHERE `type` = '' AND `smsgateway_info` LIKE '%|||%';

-- An outside organization's or practitioner's OAuth client, limited to that address book entry's Tasks and referrals.
#IfMissingColumn oauth_clients address_book_uuid
ALTER TABLE `oauth_clients` ADD COLUMN `address_book_uuid` binary(16) DEFAULT NULL COMMENT 'users.uuid of the address book entry this client acts for; limits it to that entry''s Tasks and referrals';
#EndIf

-- The background service runner can call a class method, so the phimail service names the receiver
-- directly. library/direct_message_check.inc.php, which held phimail_check(), is deleted.
-- Unguarded so a rerun from before 7.0.1 also clears the require_once that upgrade sets back.
UPDATE `background_services` SET `function` = 'OpenEMR\\Common\\DirectMessaging\\PhiMailReceiver::runBackgroundService', `require_once` = NULL
WHERE `name` = 'phimail' AND (`function` = 'phimail_check' OR `require_once` = '/library/direct_message_check.inc.php');

-- A patient app may replace its own write while it waits for review. The request keeps its id,
-- so the version it replaced is kept on the history row that records the replacement.
#IfMissingColumn patient_review_event payload
ALTER TABLE `patient_review_event`
  ADD COLUMN `payload` longtext COMMENT 'What the request held before its submitter replaced it; NULL for a status change';
#EndIf

-- A Direct message's referral: the one a sent message carried, or the one a reply was matched to (#15137).
#IfMissingColumn direct_message_log referral_id
ALTER TABLE `direct_message_log` ADD COLUMN `referral_id` bigint(20) DEFAULT NULL COMMENT 'transactions.id of the referral a sent message carried, or a received reply was matched to', ADD KEY `referral_id` (`referral_id`);
#EndIf

-- Whether staff chose a C-CDA's referral, so only a chosen one is sent with a Direct message (#15137).
#IfMissingColumn ccda transaction_chosen
ALTER TABLE `ccda` ADD COLUMN `transaction_chosen` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 when staff chose transaction_id for this C-CDA, 0 when it is the patient''s most recent referral';
#EndIf

#IfMissingColumn direct_message_log note_id
ALTER TABLE `direct_message_log` ADD COLUMN `note_id` bigint(20) DEFAULT NULL COMMENT 'pnotes.id of the note a received message was filed as';
#EndIf

-- How a referral's recipient was told about their Task, or why they weren't (#15137).
#IfNotTable referral_notice
CREATE TABLE `referral_notice` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `transaction_id` bigint(20) NOT NULL COMMENT 'transactions.id of the referral',
  `task_uuid` binary(16) NOT NULL COMMENT 'task.uuid of the Task the recipient was told about',
  `outcome` varchar(31) NOT NULL COMMENT 'ReferralNoticeOutcome: how the recipient was told, or why they were not',
  `address` varchar(255) DEFAULT NULL COMMENT 'the Direct or email address the notice went to',
  `msg_id` varchar(127) DEFAULT NULL COMMENT 'direct_message_log.msg_id of a Direct notice, which carries its delivery status',
  `detail` varchar(511) DEFAULT NULL COMMENT 'why a notice could not be sent',
  `user_id` bigint(20) DEFAULT NULL COMMENT 'users.id of who saved the referral',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `transaction_id` (`transaction_id`)
) ENGINE=InnoDB;
#EndIf

-- The 7.0.4 upgrade added the DEM interpreter_needed field with its own name in edit_options.
-- The new patient duplicate check picks fields whose edit_options contain D, case-insensitively,
-- so it took that field for one of its match fields.
#IfRow3D layout_options form_id DEM field_id interpreter_needed edit_options interpreter_needed
UPDATE `layout_options` SET `edit_options` = '' WHERE `form_id` = 'DEM' AND `field_id` = 'interpreter_needed' AND `edit_options` = 'interpreter_needed';
#EndIf

-- Receive X12 files (835, 277, 999) from X12 partners over SFTP (#15227).
#IfMissingColumn x12_partners x12_sftp_receive_dir_835
ALTER TABLE `x12_partners` ADD COLUMN `x12_sftp_receive_dir_835` varchar(255) DEFAULT NULL COMMENT 'remote folder to fetch 835 remittances from';
#EndIf

#IfMissingColumn x12_partners x12_sftp_receive_dir_277
ALTER TABLE `x12_partners` ADD COLUMN `x12_sftp_receive_dir_277` varchar(255) DEFAULT NULL COMMENT 'remote folder to fetch 277 claim status files from';
#EndIf

#IfMissingColumn x12_partners x12_sftp_receive_dir_999
ALTER TABLE `x12_partners` ADD COLUMN `x12_sftp_receive_dir_999` varchar(255) DEFAULT NULL COMMENT 'remote folder to fetch 999 acknowledgments from';
#EndIf

#IfMissingColumn x12_partners x12_sftp_receive_worked_dir
ALTER TABLE `x12_partners` ADD COLUMN `x12_sftp_receive_worked_dir` varchar(255) DEFAULT NULL COMMENT 'remote folder a fetched file is moved to; empty leaves it in place';
#EndIf

#IfNotTable x12_remote_received
CREATE TABLE `x12_remote_received` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `remote_key` char(64) NOT NULL COMMENT 'sha256 of partner, folder, name, size and modified time: one row per remote file',
  `x12_partner_id` int(11) NOT NULL,
  `remote_dir` varchar(255) NOT NULL,
  `remote_name` varchar(255) NOT NULL,
  `remote_size` bigint(20) NOT NULL,
  `remote_mtime` bigint(20) NOT NULL DEFAULT 0 COMMENT 'modified time on the remote, Unix seconds',
  `file_type` varchar(8) NOT NULL DEFAULT '' COMMENT 'X12FileType: f835, f277 or f997; empty when the file was none of the kinds its folder is for',
  `status` varchar(31) NOT NULL COMMENT 'ReceivedStatus: stored, duplicate, rejected or failed',
  `stored_name` varchar(255) NOT NULL DEFAULT '' COMMENT 'file name it was stored under on the site',
  `message` varchar(255) NOT NULL DEFAULT '' COMMENT 'why it was not stored',
  `received_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `remote_key` (`remote_key`),
  KEY `partner_status` (`x12_partner_id`, `status`)
) ENGINE=InnoDB;
#EndIf

#IfNotRow background_services name X12_SFTP_Receive
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES
('X12_SFTP_Receive', 'Receive X12 Files from X12 Partners Service', 0, 0, '2021-01-18 11:25:10', 60, 'OpenEMR\\Billing\\X12Receive\\X12ReceiveService::runBackgroundService', NULL, 100);
#EndIf

-- Patient Finder combined columns (PatientFinderBuiltInColumns). Added switched off, so a
-- site's finder only changes once an administrator enables one in Patient List Columns.
#IfNotRow2D list_options list_id ptlistcols option_id name_first_last
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'name_first_last', 'First Last', 60, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id name_first_last_middle
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'name_first_last_middle', 'First Middle Last', 70, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id city_state
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'city_state', 'City State', 80, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id address_full
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'address_full', 'Address', 90, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id address_full_country
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'address_full_country', 'Address and Country', 100, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id age
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'age', 'Age', 110, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id next_appointment
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'next_appointment', 'Next Appt', 120, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id last_appointment
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'last_appointment', 'Last Appt', 130, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id insurance_primary_provider_name
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'insurance_primary_provider_name', 'Primary Insurance', 140, 3, 0);
#EndIf

#IfNotRow2D list_options list_id ptlistcols option_id insurance_primary_policy
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `option_value`, `activity`) VALUES ('ptlistcols', 'insurance_primary_policy', 'Primary Policy Number', 150, 3, 0);
#EndIf

-- Patient Finder Detail: the layout an expanded Patient Finder row shows. Not an LBF id, since
-- every active LBF layout is offered as an encounter form. Each part has its own guard so a
-- rerun finishes an interrupted seed; the fields go in only while the layout has none, so a
-- site that removed some of them keeps its changes.
#IfNotRow layout_group_properties grp_form_id PTFINDER
INSERT INTO `layout_group_properties` (`grp_form_id`, `grp_group_id`, `grp_title`, `grp_mapping`, `grp_columns`, `grp_size`) VALUES ('PTFINDER', '', 'Patient Finder Detail', 'Core', 8, 9);
#EndIf

#IfNotRow2D layout_group_properties grp_form_id PTFINDER grp_group_id 1
INSERT INTO `layout_group_properties` (`grp_form_id`, `grp_group_id`, `grp_title`, `grp_mapping`) VALUES ('PTFINDER', '1', 'Main', '');
#EndIf

#IfNotRow layout_options form_id PTFINDER
INSERT INTO `layout_options` (`form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`, `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`) VALUES
    ('PTFINDER', 'insurance_primary_provider_name', '1', 'Insurance', 10, 2, 1, 20, 63, '', 1, 2, '', '', 'Primary insurance in effect today', 0),
    ('PTFINDER', 'sex', '1', 'Sex', 20, 1, 1, 0, 0, 'sex', 1, 2, '', '', 'Sex', 0),
    ('PTFINDER', 'insurance_primary_policy', '1', 'Insurance ID', 30, 2, 1, 20, 60, '', 1, 2, '', '["J"]', 'Policy number of the primary insurance in effect today', 0),
    ('PTFINDER', 'address_full', '1', 'Address', 40, 2, 1, 20, 200, '', 1, 7, '', '["J"]', 'Street, city, state and postal code', 0);
#EndIf

-- Patient Finder column lists: named after the finder and its tabs, so they sit together in
-- Administration > Lists. Only a name still at its default changes; a site's own name stays.
UPDATE `list_options` SET `title` = 'Patient Finder – Patient List Columns' WHERE `list_id` = 'lists' AND `option_id` = 'ptlistcols' AND `title` = 'Patient List Columns';
UPDATE `list_options` SET `title` = 'Patient Finder – Recent Patients Columns' WHERE `list_id` = 'lists' AND `option_id` = 'recent_patient_columns' AND `title` = 'Recent Patient Columns';

-- Recent Patients Use Patient List Columns: on for new installs, off here so an existing
-- site's Recent Patients tab keeps its own columns until an administrator turns it on.
-- Only a site that has been set up is changed: the installer writes every global's
-- default, so a bare database.sql (with no globals) gets the default, as a new install does.
#IfNotRow globals gl_name gbl_pt_list_recent_same_columns
INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`)
SELECT 'gbl_pt_list_recent_same_columns', 0, '0' FROM DUAL
WHERE EXISTS (SELECT 1 FROM `globals` WHERE `gl_name` = 'language_default');
#EndIf

-- Preload Translation Cache: the yes/no setting became Off ('0') / Auto ('auto') /
-- Always ('1'). Off was only ever the default, so a site still on it moves to the new
-- Auto default, which preloads only languages with few translations such as English.
-- A site that chose Always ('1') keeps it.
#IfRow2D globals gl_name translation_preload_cache gl_value 0
UPDATE `globals` SET `gl_value` = 'auto' WHERE `gl_name` = 'translation_preload_cache' AND `gl_value` = '0';
#EndIf

-- The Squad demographics field is no longer wired to any application code. Convert
-- its layout_options row from the removed ACL-selector (data_type 13) to a plain
-- textbox (data_type 2) so existing deployments that had the field visible see the
-- stored value as text instead of a broken selector. The patient_data.squad column
-- is preserved to keep any historical values; it is unused by the application and
-- may be dropped in a future release.
UPDATE `layout_options`
    SET `data_type` = 2, `fld_length` = 15, `max_length` = 32
    WHERE `form_id` = 'DEM' AND `field_id` = 'squad' AND `data_type` = 13;

-- Visit List: a provider block holding an untimed, ordered list of patients for the day. A patient
-- appointment belongs to a Visit List when its provider, date and time window match the block's;
-- pc_visit_seq is its order on the list and pc_visit_stop an optional stop number (home visits).
#IfMissingColumn openemr_postcalendar_events pc_visit_list
ALTER TABLE `openemr_postcalendar_events` ADD `pc_visit_list` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = untimed patient on a Visit List block with the same provider, date and time window';
#EndIf

#IfMissingColumn openemr_postcalendar_events pc_visit_seq
ALTER TABLE `openemr_postcalendar_events` ADD `pc_visit_seq` int(11) DEFAULT NULL COMMENT 'Order of the patient on the Visit List';
#EndIf

#IfMissingColumn openemr_postcalendar_events pc_visit_stop
ALTER TABLE `openemr_postcalendar_events` ADD `pc_visit_stop` int(11) DEFAULT NULL COMMENT 'Optional stop number; patients at one address share it';
#EndIf

#IfNotIndex openemr_postcalendar_events pc_visit_list
CREATE INDEX `pc_visit_list` ON `openemr_postcalendar_events` (`pc_aid`, `pc_eventDate`, `pc_visit_list`);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_constant_id visit_list
INSERT INTO `openemr_postcalendar_categories` (`pc_constant_id`, `pc_catname`, `pc_catcolor`, `pc_catdesc`, `pc_recurrtype`, `pc_enddate`, `pc_recurrspec`, `pc_recurrfreq`, `pc_duration`, `pc_end_date_flag`, `pc_end_date_type`, `pc_end_date_freq`, `pc_end_all_day`, `pc_dailylimit`, `pc_cattype`, `pc_active`, `pc_seq`, `aco_spec`)
SELECT 'visit_list', 'Visit List', '#9ec5fe', 'Provider block holding an untimed, ordered list of patients for the day.', 1, NULL, 'a:5:{s:17:"event_repeat_freq";s:1:"1";s:22:"event_repeat_freq_type";s:1:"4";s:19:"event_repeat_on_num";s:1:"1";s:19:"event_repeat_on_day";s:1:"0";s:20:"event_repeat_on_freq";s:1:"0";}', 0, 28800, 1, 3, 2, 0, 0, 1, 1, COALESCE(MAX(`pc_seq`), 0) + 1, 'encounters|notes' FROM `openemr_postcalendar_categories`;
#EndIf

-- Patient active status (FHIR Patient.active). Every existing patient starts active, except
-- patients with a deceased date, who become inactive with reason Deceased as of that date.
#IfMissingColumn patient_data active
ALTER TABLE `patient_data` ADD `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = active patient record (FHIR Patient.active)';
UPDATE `patient_data` SET `active` = 0 WHERE `deceased_date` IS NOT NULL AND `deceased_date` > '0000-00-00 00:00:00';
#EndIf

#IfMissingColumn patient_data inactive_reason
ALTER TABLE `patient_data` ADD `inactive_reason` varchar(63) NOT NULL DEFAULT '' COMMENT 'list_options patient_inactive_reason';
UPDATE `patient_data` SET `inactive_reason` = 'deceased' WHERE `active` = 0 AND `deceased_date` IS NOT NULL AND `deceased_date` > '0000-00-00 00:00:00';
#EndIf

#IfMissingColumn patient_data inactive_date
ALTER TABLE `patient_data` ADD `inactive_date` date DEFAULT NULL COMMENT 'Date the patient became inactive';
UPDATE `patient_data` SET `inactive_date` = DATE(`deceased_date`) WHERE `active` = 0 AND `deceased_date` IS NOT NULL AND `deceased_date` > '0000-00-00 00:00:00';
#EndIf

#IfNotIndex patient_data idx_patient_active
CREATE INDEX `idx_patient_active` ON `patient_data` (`active`);
#EndIf

#IfNotRow2D list_options list_id lists option_id patient_inactive_reason
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('lists', 'patient_inactive_reason', 'Patient Inactive Reason', 0, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'moved', 'Moved away', 10, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'transferred', 'Transferred care', 20, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'discharged', 'Discharged from practice', 30, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'deceased', 'Deceased', 40, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'duplicate', 'Duplicate record', 50, 0, 1);
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `activity`) VALUES ('patient_inactive_reason', 'other', 'Other', 60, 0, 1);
#EndIf

#IfNotRow2D layout_options form_id DEM field_id active
INSERT INTO `layout_options` (`form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`, `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`, `list_backup_id`, `source`, `conditions`, `validation`, `codes`) VALUES ('DEM','active','1','Active',2,21,1,0,0,'',1,1,'1','','Uncheck when the patient is no longer seen here (FHIR Patient.active)',0,'','F','','','');
#EndIf

#IfNotRow2D layout_options form_id DEM field_id inactive_reason
INSERT INTO `layout_options` (`form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`, `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`, `list_backup_id`, `source`, `conditions`, `validation`, `codes`) VALUES ('DEM','inactive_reason','1','Inactive Reason',4,1,1,0,0,'patient_inactive_reason',1,1,'','[\"J\"]','Why the patient is no longer active',0,'','F','a:1:{i:0;a:5:{s:2:"id";s:6:"active";s:6:"itemid";s:0:"";s:8:"operator";s:2:"se";s:5:"value";s:0:"";s:5:"andor";s:0:"";}}','','');
#EndIf

#IfNotRow2D layout_options form_id DEM field_id inactive_date
INSERT INTO `layout_options` (`form_id`, `field_id`, `group_id`, `title`, `seq`, `data_type`, `uor`, `fld_length`, `max_length`, `list_id`, `titlecols`, `datacols`, `default_value`, `edit_options`, `description`, `fld_rows`, `list_backup_id`, `source`, `conditions`, `validation`, `codes`) VALUES ('DEM','inactive_date','1','Inactive Date',6,4,1,0,10,'',1,1,'','','Date the patient became inactive',0,'','F','a:1:{i:0;a:5:{s:2:"id";s:6:"active";s:6:"itemid";s:0:"";s:8:"operator";s:2:"se";s:5:"value";s:0:"";s:5:"andor";s:0:"";}}','','');
#EndIf

-- Unattended ERA posting (#15227): the user a partner's received 835s are posted as, what
-- became of each received file, and one row per check and per claim payment.
#IfMissingColumn x12_partners x12_era_auto_post_user
ALTER TABLE `x12_partners` ADD `x12_era_auto_post_user` bigint(20) DEFAULT NULL COMMENT 'users.id that received 835s are posted as, unattended; empty leaves them for a person to post';
#EndIf

#IfMissingColumn x12_remote_received auto_post_status
ALTER TABLE `x12_remote_received` ADD `auto_post_status` varchar(31) NOT NULL DEFAULT '' COMMENT 'AutoPostFileStatus: empty when the file is not for unattended posting; else pending, running, done, unreadable or interrupted';
#EndIf

#IfNotTable era_auto_post_check
CREATE TABLE `era_auto_post_check` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `received_id` bigint(20) NOT NULL COMMENT 'x12_remote_received.id of the 835',
  `sequence` int(11) NOT NULL COMMENT 'position of the check in the file, from 1',
  `check_number` varchar(255) NOT NULL DEFAULT '' COMMENT 'TRN02',
  `check_date` varchar(8) NOT NULL DEFAULT '' COMMENT 'BPR16, yyyymmdd',
  `payer_name` varchar(255) NOT NULL DEFAULT '' COMMENT 'N1*PR',
  `payer_id` int(11) NOT NULL DEFAULT 0 COMMENT 'insurance_companies.id the check was posted for; 0 when none was found',
  `check_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'BPR02',
  `claim_total` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'sum of the claim payments (CLP04)',
  `plb_total` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'sum of the provider-level adjustments (PLB), which the payer takes off the claim payments',
  `plb_reasons` varchar(255) NOT NULL DEFAULT '' COMMENT 'PLB adjustment reason codes, comma separated',
  `status` varchar(31) NOT NULL COMMENT 'CheckStatus: posted or held',
  `hold_reason` varchar(31) NOT NULL DEFAULT '' COMMENT 'HoldReason; empty when the check was posted',
  `session_id` bigint(20) NOT NULL DEFAULT 0 COMMENT 'ar_session.session_id posted to; 0 when held',
  `processed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `received_sequence` (`received_id`, `sequence`),
  KEY `check_number` (`check_number`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable era_auto_post_claim
CREATE TABLE `era_auto_post_claim` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `check_id` bigint(20) NOT NULL COMMENT 'era_auto_post_check.id',
  `sequence` int(11) NOT NULL COMMENT 'position of the claim payment in the check, from 1',
  `our_claim_id` varchar(255) NOT NULL DEFAULT '' COMMENT 'CLP01',
  `payer_claim_id` varchar(255) NOT NULL DEFAULT '' COMMENT 'CLP07',
  `patient_name` varchar(255) NOT NULL DEFAULT '' COMMENT 'NM1*QC, as the payer sent it',
  `pid` bigint(20) NOT NULL DEFAULT 0 COMMENT '0 when the claim was not found',
  `encounter` bigint(20) NOT NULL DEFAULT 0 COMMENT '0 when the claim was not found',
  `payer_level` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'insurance level the payer processed the claim at, 1 to 3',
  `claim_status_code` varchar(8) NOT NULL DEFAULT '' COMMENT 'CLP02',
  `outcome` varchar(31) NOT NULL COMMENT 'ClaimOutcome: posted, review or skipped',
  `reasons` varchar(255) NOT NULL DEFAULT '' COMMENT 'why it needs review or was skipped, comma separated; empty when posted',
  `claim_payment` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'CLP04',
  `payments_posted` decimal(12,2) NOT NULL DEFAULT 0.00,
  `adjustments_posted` decimal(12,2) NOT NULL DEFAULT 0.00,
  `charges_added` decimal(12,2) NOT NULL DEFAULT 0.00,
  `level_closed` tinyint(1) NOT NULL DEFAULT 0,
  `secondary_queued` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `check_sequence` (`check_id`, `sequence`),
  KEY `outcome` (`outcome`),
  KEY `patient_encounter` (`pid`, `encounter`)
) ENGINE=InnoDB;
#EndIf

-- v_database 583: the service facility's FDA (MQSA) mammography certification number, sent on a
-- professional claim for a mammogram (837P loop 2300 REF*EW).
#IfMissingColumn facility mammography_cert_number
ALTER TABLE `facility` ADD `mammography_cert_number` varchar(30) DEFAULT NULL COMMENT 'FDA (MQSA) mammography certification number, sent as REF*EW on the 837P';
#EndIf

-- v_database 584: the Service Category for codes billed for reporting only, at no charge. A claim
-- line whose code is in it is not warned about for having no charge.
#IfNotRow2D list_options list_id superbill option_id quality_measures
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`) VALUES ('superbill', 'quality_measures', 'Quality Measures', 10);
#EndIf

-- v_database 585: the ERA worklist's "worked" mark, with who set it and when, on a claim payment
-- left for review and on a received 835 that was not posted unattended.
#IfMissingColumn era_auto_post_claim worked_by
ALTER TABLE `era_auto_post_claim` ADD `worked_by` bigint(20) NOT NULL DEFAULT 0 COMMENT 'users.id of who marked the claim payment worked on the ERA worklist; 0 when not marked';
#EndIf

#IfMissingColumn era_auto_post_claim worked_at
ALTER TABLE `era_auto_post_claim` ADD `worked_at` datetime DEFAULT NULL COMMENT 'when the claim payment was marked worked; NULL when not marked';
#EndIf

#IfMissingColumn x12_remote_received worked_by
ALTER TABLE `x12_remote_received` ADD `worked_by` bigint(20) NOT NULL DEFAULT 0 COMMENT 'users.id of who marked the file worked on the ERA worklist; 0 when not marked';
#EndIf

#IfMissingColumn x12_remote_received worked_at
ALTER TABLE `x12_remote_received` ADD `worked_at` datetime DEFAULT NULL COMMENT 'when the file was marked worked; NULL when not marked';
#EndIf

-- v_database 586: the Service Category for CLIA-covered laboratory codes. A claim that bills a code in it
-- carries the billing facility's CLIA number (837P loop 2300 REF*X4) for any payer; Medicare Part B always does.
#IfNotRow2D list_options list_id superbill option_id laboratory
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`) VALUES ('superbill', 'laboratory', 'Laboratory', 20);
#EndIf

-- v_database 587: a provider can hold more than one taxonomy code; users.taxonomy stays the primary one.
#IfNotTable users_taxonomy
CREATE TABLE `users_taxonomy` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'row id',
  `user_id` bigint(20) NOT NULL COMMENT 'users.id',
  `taxonomy` varchar(30) NOT NULL COMMENT 'additional NUCC provider taxonomy code; users.taxonomy stays the primary',
  `seq` int(11) NOT NULL DEFAULT 0 COMMENT 'order of the additional codes, from 0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_taxonomy` (`user_id`, `taxonomy`)
) ENGINE=InnoDB COMMENT='additional taxonomy codes of a provider (users.taxonomy is the primary)';
#EndIf

-- v_database 588: the taxonomy code an encounter was done under, one of the provider's codes (users.taxonomy or users_taxonomy).
#IfMissingColumn form_encounter provider_taxonomy
ALTER TABLE `form_encounter` ADD COLUMN `provider_taxonomy` VARCHAR(30) DEFAULT NULL COMMENT 'taxonomy code the visit was done under, one of the provider codes; empty means the primary' AFTER `provider_id`;
#EndIf

-- v_database 589: observations and vitals recorded from a questionnaire's answers name the item
-- and answer they came from, so recording them again updates them instead of adding more.
#IfMissingColumn form_observation questionnaire_item_link_id
ALTER TABLE `form_observation` ADD `questionnaire_item_link_id` varbinary(255) DEFAULT NULL COMMENT 'linkId of the questionnaire item an observation was recorded from; binary, so it compares case-sensitively, as FHIR linkIds do';
#EndIf

#IfMissingColumn form_observation answer_index
ALTER TABLE `form_observation` ADD `answer_index` int(11) DEFAULT NULL COMMENT 'which answer to that item, from 0, in response order';
#EndIf

#IfNotIndex form_observation questionnaire_answer
ALTER TABLE `form_observation` ADD UNIQUE KEY `questionnaire_answer` (`questionnaire_response_id`, `questionnaire_item_link_id`, `answer_index`);
#EndIf

#IfMissingColumn form_vitals questionnaire_response_id
ALTER TABLE `form_vitals` ADD `questionnaire_response_id` bigint(21) DEFAULT NULL COMMENT 'questionnaire_response.id the vitals were recorded from';
#EndIf

#IfNotIndex form_vitals questionnaire_response
ALTER TABLE `form_vitals` ADD KEY `questionnaire_response` (`questionnaire_response_id`);
#EndIf

-- v_database 589: Observation form ids come from one sequence row, so two saves at once can no
-- longer both take MAX + 1. It starts at the largest id or form_id already used.
#IfNotTable form_observation_sequence
CREATE TABLE `form_observation_sequence` (
  `id` bigint(20) unsigned NOT NULL DEFAULT 0 COMMENT 'the last form_id given to an Observation form; one row'
) ENGINE=InnoDB COMMENT='Hands out form_observation.form_id, through the ObservationFormIds service';
#EndIf

-- Seeded apart from the create, and only while the table is empty, so an upgrade stopped
-- between the two seeds it on the next run, and a seeded table is never seeded again.
#IfTable form_observation_sequence
INSERT INTO `form_observation_sequence` (`id`) SELECT `seed`.`id` FROM (SELECT GREATEST(COALESCE(MAX(`id`), 0), COALESCE(MAX(`form_id`), 0)) AS `id` FROM `form_observation`) AS `seed` WHERE NOT EXISTS (SELECT 1 FROM `form_observation_sequence`);
#EndIf

-- v_database 590: a questionnaire can be kept from starting new recordings of observations and
-- vitals from its answers, from Questionnaire Availability. Existing questionnaires keep recording.
#IfMissingColumn questionnaire_repository record_observations
ALTER TABLE `questionnaire_repository` ADD `record_observations` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'whether accepted answers may start recording observations and vitals; 0 starts no new recording, and one already made is kept up to date';
#EndIf

-- v_database 591: recording a questionnaire response again changes only the vital signs it wrote,
-- and only while they still hold the value it wrote, so a clinician's edits in the Vitals form are
-- kept. Vitals forms recorded before this treat every reading they hold as the response's, which
-- is how they were rewritten until now. Seeded in the same block as the create, so it runs once.
-- Every value is cast, so each branch of the UNION has the connection's collation.
#IfNotTable questionnaire_vitals_recorded
CREATE TABLE `questionnaire_vitals_recorded` (
  `form_vitals_id` bigint(20) NOT NULL COMMENT 'form_vitals.id of the Vitals form a questionnaire response recorded',
  `vital_column` varchar(31) NOT NULL COMMENT 'a form_vitals column the response wrote',
  `recorded_value` varchar(255) DEFAULT NULL COMMENT 'the value it wrote, as stored; a different value now means someone edited it, and NULL that someone has',
  PRIMARY KEY (`form_vitals_id`, `vital_column`)
) ENGINE=InnoDB COMMENT='Which vital signs a questionnaire response wrote, so recording again leaves edits by hand alone';
INSERT INTO `questionnaire_vitals_recorded` (`form_vitals_id`, `vital_column`, `recorded_value`)
SELECT `id`, 'bps', CAST(`bps` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `bps` IS NOT NULL AND `bps` <> ''
UNION ALL SELECT `id`, 'bpd', CAST(`bpd` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `bpd` IS NOT NULL AND `bpd` <> ''
UNION ALL SELECT `id`, 'weight', CAST(`weight` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `weight` IS NOT NULL AND `weight` <> 0
UNION ALL SELECT `id`, 'height', CAST(`height` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `height` IS NOT NULL AND `height` <> 0
UNION ALL SELECT `id`, 'temperature', CAST(`temperature` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `temperature` IS NOT NULL AND `temperature` <> 0
UNION ALL SELECT `id`, 'pulse', CAST(`pulse` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `pulse` IS NOT NULL AND `pulse` <> 0
UNION ALL SELECT `id`, 'respiration', CAST(`respiration` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `respiration` IS NOT NULL AND `respiration` <> 0
UNION ALL SELECT `id`, 'BMI', CAST(`BMI` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `BMI` IS NOT NULL AND `BMI` <> 0
UNION ALL SELECT `id`, 'head_circ', CAST(`head_circ` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `head_circ` IS NOT NULL AND `head_circ` <> 0
UNION ALL SELECT `id`, 'oxygen_saturation', CAST(`oxygen_saturation` AS char) FROM `form_vitals` WHERE `questionnaire_response_id` IS NOT NULL AND `oxygen_saturation` IS NOT NULL AND `oxygen_saturation` <> 0;
#EndIf

-- 6.0.0-to-6.1.0 seeded a WenoExchange background service pointing at /library/weno_log_sync.php
-- and start_weno(), neither of which exists in core. The Weno module registers its own
-- WenoExchange row (scripts/weno_log_sync.php, downloadWenoPrescriptionLog) when it is installed.
#IfRow2D background_services name WenoExchange require_once /library/weno_log_sync.php
DELETE FROM `background_services` WHERE `name` = 'WenoExchange' AND `require_once` = '/library/weno_log_sync.php';
#EndIf

-- v_database 593: patient flags. Practices define flags (patient_flag_definition) and their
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
