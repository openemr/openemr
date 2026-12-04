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
