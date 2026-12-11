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

-- OIDC sign-in: link local users to external identities, and list OIDC tokens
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

-- jwt_grant_history also records OIDC ID tokens, under the issuer URL, so
-- an OAuth client cannot record a key first and block a user's sign-in.
#IfNotColumnType jwt_grant_history client_id varchar(255)
ALTER TABLE `jwt_grant_history`
    MODIFY `client_id` varchar(255) NOT NULL COMMENT 'oauth_clients.client_id, or the issuer URL for an OIDC ID token';
#EndIf
