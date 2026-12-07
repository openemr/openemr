#used for cleaning up the tables if needed
#DROP TABLE IF EXISTS ehi_export_job_task_patients;
#DROP table IF EXISTS ehi_export_job_tasks;
#DROP TABLE IF EXISTS ehi_export_job_patients;
#DROP TABLE IF EXISTS ehi_export_job;

#IfNotTable ehi_export_job
CREATE TABLE `ehi_export_job`(
   `ehi_export_job_id` int(11) NOT NULL AUTO_INCREMENT,
   `uuid` BINARY(16) DEFAULT NULL,
   `user_id` BIGINT(20) NOT NULL COMMENT 'FK to users.id - represents the user that started the export process',
   `creation_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
   `completion_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
   `status` VARCHAR(20) NOT NULL DEFAULT 'processing' COMMENT 'processing=export in progress, failed=error occurred in one or more tasks, completed=export completed without errors',
   `include_patient_documents` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=Include patient documents into zip export, 0=no patient documents included in the export',
   `document_limit_size` INT(11) UNSIGNED NOT NULL DEFAULT 524288000 COMMENT 'The batch zip file export size, default set to 500MB max value size is 4GB',
   PRIMARY KEY(`ehi_export_job_id`),
   CONSTRAINT `FK_ehi_export_job_users` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = INNODB COMMENT = 'User initiated export of patient electronic health info.';
#EndIf

#IfNotTable ehi_export_job_patients
CREATE TABLE `ehi_export_job_patients`(
     `ehi_export_job_id` int(11) NOT NULL,
     `pid`  BIGINT(20) NOT NULL,
     -- join tables should always cascade
     PRIMARY KEY(`ehi_export_job_id`, `pid`),
     CONSTRAINT `FK_ehi_export_job_patients_job_id` FOREIGN KEY (`ehi_export_job_id`) REFERENCES `ehi_export_job`(`ehi_export_job_id`) ON DELETE CASCADE ON UPDATE CASCADE,
     CONSTRAINT `FK_ehi_export_job_patients_patient_id` FOREIGN KEY (`pid`) REFERENCES `patient_data`(`pid`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE = INNODB COMMENT = 'Patients to be exported in the ehi_export_job';
#EndIf

#IfNotTable ehi_export_job_tasks
CREATE TABLE `ehi_export_job_tasks`(
     `ehi_task_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
     `ehi_export_job_id` int(11) NOT NULL,
     `export_document_id` int(11) COMMENT 'FK to documents.id - represents the document result file that was created as part of this task',
#      `export_document_size_limit` int(11) DEFAULT 525312500 COMMENT 'The patient documents export size, default set to 500MB',
     `creation_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
     `completion_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
     `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending=task export has not started, processing=task export in progress, failed=error occurred in the task, completed=export task completed without errors',
     `error_message` TEXT COMMENT 'The error that occurred in the export process, only populated if status=failed',
     `exported_result` TEXT COMMENT 'The JSON encoded result of the export process, populated during processing for status updates',
     PRIMARY KEY(`ehi_task_id`),
     CONSTRAINT `FK_task_ehi_export_job_id` FOREIGN KEY (`ehi_export_job_id`) REFERENCES `ehi_export_job`(`ehi_export_job_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT `FK_task_ehi_export_document_id` FOREIGN KEY (`export_document_id`) REFERENCES `documents`(`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = INNODB COMMENT = 'Export task for a subset of patients in the export job';
#EndIf

#IfNotTable ehi_export_job_task_patients
CREATE TABLE `ehi_export_job_task_patients`(
  `ehi_task_id` BIGINT(20) NOT NULL,
  `pid`  BIGINT(20) NOT NULL,
-- join tables should always cascade
  PRIMARY KEY(`ehi_task_id`, `pid`),
  CONSTRAINT `FK_ehi_export_job_task_patients_job_id` FOREIGN KEY (`ehi_task_id`) REFERENCES `ehi_export_job_tasks`(`ehi_task_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `FK_ehi_export_job_task_patients_patient_id` FOREIGN KEY (`pid`) REFERENCES `patient_data`(`pid`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE = INNODB COMMENT = 'Patients to be exported in the ehi_export_job_tasks';
#EndIf

#IfNotRow categories name EHI Export Zip File
INSERT INTO categories(`id`,`name`, `value`, `parent`, `lft`, `rght`, `aco_spec`) select (select MAX(id) from categories) + 1, 'EHI Export Zip File', '', 1, rght, rght + 1, 'admin|super' from categories where name = 'Categories';
UPDATE categories SET rght = rght + 2 WHERE name = 'Categories';
UPDATE categories_seq SET id = (select MAX(id) from categories);
#EndIf

#IfMissingColumn ehi_export_job_tasks exported_result
ALTER TABLE ehi_export_job_tasks ADD COLUMN `exported_result` TEXT COMMENT 'The JSON encoded result of the export process, populated during processing for status updates';
#EndIf

#IfNotTable ehi_import_batch
CREATE TABLE `ehi_import_batch` (
    `id` BIGINT(20) NOT NULL AUTO_INCREMENT COMMENT 'Batch id, shown by the import command and passed to the rollback command',
    `source_format` VARCHAR(20) NOT NULL COMMENT 'Format of the imported files, e.g. ehi-csv',
    `source_system` VARCHAR(64) NOT NULL COMMENT 'Name the user gave the system the data came from; source ids are unique per source system',
    `source_path` VARCHAR(1024) NOT NULL COMMENT 'Directory the files were read from',
    `source_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 over the imported files, to tell whether a re-run used the same data',
    `user_id` BIGINT(20) NOT NULL COMMENT 'FK to users.id - the user the import was run as',
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the import started',
    `finished_at` DATETIME DEFAULT NULL COMMENT 'When the import or its rollback finished; NULL while running',
    `status` VARCHAR(20) NOT NULL DEFAULT 'running' COMMENT 'running, completed, failed (nothing written) or rolled_back',
    `rows_read` INT(11) NOT NULL DEFAULT 0 COMMENT 'Source rows read',
    `rows_inserted` INT(11) NOT NULL DEFAULT 0 COMMENT 'Rows written as new OpenEMR records',
    `rows_linked` INT(11) NOT NULL DEFAULT 0 COMMENT 'Rows matched to an OpenEMR record that already existed',
    `rows_skipped` INT(11) NOT NULL DEFAULT 0 COMMENT 'Rows skipped because an earlier batch already imported them',
    PRIMARY KEY (`id`),
    KEY `ehi_import_batch_user_id` (`user_id`),
    CONSTRAINT `FK_ehi_import_batch_users` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB COMMENT='One run of the EHI importer';
#EndIf

#IfNotTable ehi_import_source_map
CREATE TABLE `ehi_import_source_map` (
    `id` BIGINT(20) NOT NULL AUTO_INCREMENT COMMENT 'Row id; rollback undoes rows in reverse id order',
    `batch_id` BIGINT(20) NOT NULL COMMENT 'FK to ehi_import_batch.id - the batch that mapped this source row',
    `source_system` VARCHAR(64) NOT NULL COMMENT 'Copy of ehi_import_batch.source_system, so the unique key spans batches',
    `source_table` VARCHAR(64) NOT NULL COMMENT 'EHI table the source row came from, e.g. insurance_companies',
    `source_id` VARCHAR(255) NOT NULL COMMENT 'The row id in the source system',
    `target_table` VARCHAR(64) NOT NULL COMMENT 'OpenEMR table the row was written to or matched in',
    `target_id` BIGINT(20) NOT NULL COMMENT 'Id of the OpenEMR record in target_table; not a database FK because target_table varies',
    `created` TINYINT(1) NOT NULL COMMENT '1=the import created the record and rollback deletes it, 0=the row was matched to an existing record and rollback leaves it',
    PRIMARY KEY (`id`),
    UNIQUE KEY `ehi_import_source_map_source` (`source_system`, `source_table`, `source_id`),
    KEY `ehi_import_source_map_batch_id` (`batch_id`),
    CONSTRAINT `FK_ehi_import_source_map_batch` FOREIGN KEY (`batch_id`) REFERENCES `ehi_import_batch` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB COMMENT='Maps each imported source row to the OpenEMR record it became, for re-runs, id remapping and rollback';
#EndIf

#IfNotTable ehi_import_switch
CREATE TABLE `ehi_import_switch` (
    `id` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Always 1: the table holds at most one row, present only while import is turned on',
    `enabled_until` DATETIME NOT NULL COMMENT 'Import turns itself off at this time',
    `enabled_by` BIGINT(20) NOT NULL COMMENT 'FK to users.id - the administrator who turned import on',
    `enabled_at` DATETIME NOT NULL COMMENT 'When import was turned on',
    PRIMARY KEY (`id`),
    KEY `ehi_import_switch_enabled_by` (`enabled_by`),
    CONSTRAINT `FK_ehi_import_switch_users` FOREIGN KEY (`enabled_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB COMMENT='Whether EHI import is turned on; no row means off';
#EndIf
