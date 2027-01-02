--
--  Comment Meta Language Constructs:
--
--  #IfNotTable
--    argument: table_name
--    behavior: if the table_name does not exist,  the block will be executed

--  #IfTable
--    argument: table_name
--    behavior: if the table_name does exist, the block will be executed

--  #IfMissingColumn
--    arguments: table_name colname
--    behavior:  if the colname in the table_name table does not exist,  the block will be executed

--  #IfNotColumnType
--    arguments: table_name colname value
--    behavior:  If the table table_name does not have a column colname with a data type equal to value, then the block will be executed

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

--  #IfNotIndex
--    desc:      This function will allow adding of indexes/keys.
--    arguments: table_name colname
--    behavior:  If the index does not exist, it will be created

--  #EndIf
--    all blocks are terminated with and #EndIf statement.

#IfNotTable api_write_audit
CREATE TABLE `api_write_audit` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Unique identifier for the audit record',
  `created_time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Time when the successful FHIR write was recorded',
  `client_id` varchar(80) NOT NULL COMMENT 'OAuth2 client identifier that performed the write',
  `user_id` bigint(20) DEFAULT NULL COMMENT 'OpenEMR user id associated with the request, when available',
  `patient_id` bigint(20) DEFAULT NULL COMMENT 'OpenEMR patient id affected by the write, when known',
  `resource_type` varchar(80) NOT NULL COMMENT 'FHIR resource type written',
  `resource_uuid` varchar(80) NOT NULL COMMENT 'UUID of the FHIR resource written',
  `action` enum('create','update','delete') NOT NULL COMMENT 'Successful write operation recorded',
  `scope` text NOT NULL COMMENT 'OAuth2 scope authorizing the write',
  `token_id` varchar(80) NOT NULL COMMENT 'Identifier of the access token authorizing the write',
  `before_snapshot` longtext DEFAULT NULL COMMENT 'Persisted resource before an update when Full Logging is enabled',
  `after_snapshot` longtext DEFAULT NULL COMMENT 'Persisted resource after a write when Full Logging is enabled',
  PRIMARY KEY (`id`),
  KEY `idx_api_write_audit_client_time` (`client_id`, `created_time`),
  KEY `idx_api_write_audit_user_time` (`user_id`, `created_time`),
  KEY `idx_api_write_audit_patient_time` (`patient_id`, `created_time`),
  KEY `idx_api_write_audit_resource` (`resource_type`, `resource_uuid`),
  KEY `idx_api_write_audit_token` (`token_id`)
) ENGINE = InnoDB COMMENT = 'Immutable audit records for successful OAuth2 FHIR resource writes';
#EndIf

#IfMissingColumn api_log api_write_audit_id
ALTER TABLE `api_log`
  ADD COLUMN `api_write_audit_id` bigint(20) DEFAULT NULL COMMENT 'API write audit record associated with this request, when present';
#EndIf

#IfNotIndex api_log idx_api_log_write_audit
ALTER TABLE `api_log`
  ADD KEY `idx_api_log_write_audit` (`api_write_audit_id`),
  ADD CONSTRAINT `fk_api_log_write_audit`
  FOREIGN KEY (`api_write_audit_id`) REFERENCES `api_write_audit` (`id`);
#EndIf

ALTER TABLE `api_log` COMMENT = 'API request and response audit log entries';
