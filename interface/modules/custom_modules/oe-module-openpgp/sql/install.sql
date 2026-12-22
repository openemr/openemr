--
-- OpenPGP module install SQL
--
-- @package   OpenEMR
-- @link      https://www.open-emr.org
-- @author    Supermagnum <krbjhvee@online.no>
-- @copyright Copyright (c) 2026 Supermagnum
-- @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
--

#IfNotTable openpgp_keys
CREATE TABLE IF NOT EXISTS `openpgp_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'NULL = site key; otherwise users.id (includes address-book contacts)',
  `fingerprint` VARCHAR(64) NOT NULL COMMENT '40 or 64 hex characters',
  `armored_public_key` MEDIUMTEXT NOT NULL,
  `armored_secret_encrypted` MEDIUMTEXT DEFAULT NULL COMMENT 'CryptoGen-encrypted secret key; site/user server-mode only',
  `passphrase_encrypted` TEXT DEFAULT NULL COMMENT 'CryptoGen-encrypted passphrase; never logged',
  `verified_by` BIGINT UNSIGNED DEFAULT NULL COMMENT 'users.id who verified the fingerprint',
  `verified_at` DATETIME DEFAULT NULL,
  `verification_method` VARCHAR(32) DEFAULT NULL COMMENT 'e.g. phone, in_person',
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_keys_fingerprint` (`fingerprint`),
  KEY `idx_openpgp_keys_user_id` (`user_id`),
  KEY `idx_openpgp_keys_revoked_at` (`revoked_at`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_signatures
CREATE TABLE IF NOT EXISTS `openpgp_signatures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_type` VARCHAR(16) NOT NULL COMMENT 'document | esign',
  `target_id` BIGINT UNSIGNED NOT NULL,
  `key_fingerprint` VARCHAR(64) NOT NULL,
  `payload` MEDIUMTEXT DEFAULT NULL COMMENT 'canonical JSON; NULL for documents',
  `payload_sha3_512` CHAR(128) NOT NULL,
  `armored_signature` MEDIUMTEXT NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_signatures_target` (`target_type`, `target_id`),
  KEY `idx_openpgp_signatures_fingerprint` (`key_fingerprint`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_transfers
CREATE TABLE IF NOT EXISTS `openpgp_transfers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direction` VARCHAR(8) NOT NULL COMMENT 'export | import',
  `channel` VARCHAR(8) NOT NULL COMMENT 'usb | email',
  `pid` BIGINT UNSIGNED NOT NULL,
  `counterparty_key_fingerprint` VARCHAR(64) DEFAULT NULL,
  `package_sha3_512` CHAR(128) NOT NULL,
  `manifest` JSON NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_transfers_pid` (`pid`),
  KEY `idx_openpgp_transfers_user_id` (`user_id`),
  KEY `idx_openpgp_transfers_created` (`created`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_user_security
CREATE TABLE IF NOT EXISTS `openpgp_user_security` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `card_login_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `webauthn_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `card_lock_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `password_only` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Admin override: skip card/WebAuthn step',
  `last_heartbeat` DATETIME DEFAULT NULL,
  `two_hop_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `wot_revoked` TINYINT(1) NOT NULL DEFAULT 0,
  `wot_revoked_at` DATETIME DEFAULT NULL,
  `wot_revoked_by` BIGINT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_login_challenges
CREATE TABLE IF NOT EXISTS `openpgp_login_challenges` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `challenge` VARCHAR(128) NOT NULL,
  `purpose` VARCHAR(16) NOT NULL COMMENT 'card | webauthn',
  `payload` VARCHAR(255) NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_login_challenges_challenge` (`challenge`),
  KEY `idx_openpgp_login_challenges_user` (`user_id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_webauthn_credentials
CREATE TABLE IF NOT EXISTS `openpgp_webauthn_credentials` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `credential_id` VARCHAR(512) NOT NULL,
  `public_key_pem` TEXT NOT NULL,
  `sign_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_webauthn_credential_id` (`credential_id`),
  KEY `idx_openpgp_webauthn_user` (`user_id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_sensitive_notes
CREATE TABLE IF NOT EXISTS `openpgp_sensitive_notes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pid` BIGINT UNSIGNED NOT NULL,
  `author_user_id` BIGINT UNSIGNED NOT NULL,
  `ciphertext` MEDIUMTEXT NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_sensitive_notes_pid` (`pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_audit_chain
CREATE TABLE IF NOT EXISTS `openpgp_audit_chain` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `prev_hash` CHAR(128) NOT NULL,
  `payload` TEXT NOT NULL,
  `entry_hash` CHAR(128) NOT NULL,
  `site_signature` MEDIUMTEXT DEFAULT NULL,
  `signed_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_audit_chain_hash` (`entry_hash`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_key_signatures
CREATE TABLE IF NOT EXISTS `openpgp_key_signatures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `signer_fingerprint` VARCHAR(64) NOT NULL,
  `signed_fingerprint` VARCHAR(64) NOT NULL,
  `armored_signature` MEDIUMTEXT NOT NULL,
  `signed_key_armored` MEDIUMTEXT NOT NULL,
  `notations` TEXT DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME DEFAULT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_key_signatures_signed` (`signed_fingerprint`),
  KEY `idx_openpgp_key_signatures_signer` (`signer_fingerprint`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_trust_anchors
CREATE TABLE IF NOT EXISTS `openpgp_trust_anchors` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `fingerprint` VARCHAR(64) NOT NULL,
  `label` VARCHAR(255) NOT NULL DEFAULT '',
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_trust_anchors_fp` (`fingerprint`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_trust_policies
CREATE TABLE IF NOT EXISTS `openpgp_trust_policies` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `min_signers` INT UNSIGNED NOT NULL DEFAULT 1,
  `max_hops` INT UNSIGNED NOT NULL DEFAULT 2,
  `require_two_hop_verification` TINYINT(1) NOT NULL DEFAULT 1,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_wot_access_log
CREATE TABLE IF NOT EXISTS `openpgp_wot_access_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `pid` BIGINT UNSIGNED NOT NULL,
  `allowed` TINYINT(1) NOT NULL,
  `trust_level` VARCHAR(32) NOT NULL,
  `trust_path` TEXT NOT NULL,
  `supervisor` VARCHAR(64) DEFAULT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `break_glass` TINYINT(1) NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_wot_access_log_user` (`user_id`),
  KEY `idx_openpgp_wot_access_log_pid` (`pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_wot_patient_grants
CREATE TABLE IF NOT EXISTS `openpgp_wot_patient_grants` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `pid` BIGINT UNSIGNED NOT NULL,
  `granted_by` BIGINT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `expires_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_wot_grants_user_pid` (`user_id`, `pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_break_glass
CREATE TABLE IF NOT EXISTS `openpgp_break_glass` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `pid` BIGINT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `flagged_for_review` TINYINT(1) NOT NULL DEFAULT 1,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_break_glass_user_pid` (`user_id`, `pid`)
) ENGINE=InnoDB;
#EndIf
