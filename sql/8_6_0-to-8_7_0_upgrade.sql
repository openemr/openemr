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

-- Eye Form additions carried from 8.5.0-to-8.6.0 so upgrading a
-- v8.6.0 database reaches the same schema as a fresh install
-- (upgrade-parity compares against the newest upgrade file).
-- Eye Form drawing, refraction and practice display settings.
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

