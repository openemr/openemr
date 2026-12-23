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
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned DEFAULT NULL COMMENT 'NULL = site key; otherwise users.id (includes address-book contacts)',
  `fingerprint` varchar(64) NOT NULL COMMENT '40 or 64 hex characters',
  `armored_public_key` mediumtext NOT NULL,
  `armored_secret_encrypted` mediumtext DEFAULT NULL COMMENT 'CryptoGen-encrypted secret key; site/user server-mode only',
  `passphrase_encrypted` text DEFAULT NULL COMMENT 'CryptoGen-encrypted passphrase; never logged',
  `verified_by` bigint unsigned DEFAULT NULL COMMENT 'users.id who verified the fingerprint',
  `verified_at` DATETIME DEFAULT NULL,
  `verification_method` varchar(32) DEFAULT NULL COMMENT 'e.g. phone, in_person',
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
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `target_type` varchar(16) NOT NULL COMMENT 'document | esign',
  `target_id` bigint unsigned NOT NULL,
  `key_fingerprint` varchar(64) NOT NULL,
  `payload` mediumtext DEFAULT NULL COMMENT 'canonical JSON; NULL for documents',
  `payload_sha3_512` char(128) NOT NULL,
  `armored_signature` mediumtext NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_signatures_target` (`target_type`, `target_id`),
  KEY `idx_openpgp_signatures_fingerprint` (`key_fingerprint`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_transfers
CREATE TABLE IF NOT EXISTS `openpgp_transfers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `direction` varchar(8) NOT NULL COMMENT 'export | import',
  `channel` varchar(8) NOT NULL COMMENT 'usb | email',
  `pid` bigint unsigned NOT NULL,
  `counterparty_key_fingerprint` varchar(64) DEFAULT NULL,
  `package_sha3_512` char(128) NOT NULL,
  `manifest` json NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_transfers_pid` (`pid`),
  KEY `idx_openpgp_transfers_user_id` (`user_id`),
  KEY `idx_openpgp_transfers_created` (`created`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_user_security
CREATE TABLE IF NOT EXISTS `openpgp_user_security` (
  `user_id` bigint unsigned NOT NULL,
  `card_login_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `webauthn_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `card_lock_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `password_only` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Admin override: skip card/WebAuthn step',
  `last_heartbeat` DATETIME DEFAULT NULL,
  `two_hop_verified` tinyint(1) NOT NULL DEFAULT 0,
  `wot_revoked` tinyint(1) NOT NULL DEFAULT 0,
  `wot_revoked_at` DATETIME DEFAULT NULL,
  `wot_revoked_by` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_login_challenges
CREATE TABLE IF NOT EXISTS `openpgp_login_challenges` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `challenge` varchar(128) NOT NULL,
  `purpose` varchar(16) NOT NULL COMMENT 'card | webauthn',
  `payload` varchar(255) NOT NULL,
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
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `credential_id` varchar(512) NOT NULL,
  `public_key_pem` text NOT NULL,
  `sign_count` int unsigned NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_webauthn_credential_id` (`credential_id`),
  KEY `idx_openpgp_webauthn_user` (`user_id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_sensitive_notes
CREATE TABLE IF NOT EXISTS `openpgp_sensitive_notes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `pid` bigint unsigned NOT NULL,
  `author_user_id` bigint unsigned NOT NULL,
  `ciphertext` mediumtext NOT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_sensitive_notes_pid` (`pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_audit_chain
CREATE TABLE IF NOT EXISTS `openpgp_audit_chain` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `prev_hash` char(128) NOT NULL,
  `payload` text NOT NULL,
  `entry_hash` char(128) NOT NULL,
  `site_signature` mediumtext DEFAULT NULL,
  `signed_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_audit_chain_hash` (`entry_hash`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_key_signatures
CREATE TABLE IF NOT EXISTS `openpgp_key_signatures` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `signer_fingerprint` varchar(64) NOT NULL,
  `signed_fingerprint` varchar(64) NOT NULL,
  `armored_signature` mediumtext NOT NULL,
  `signed_key_armored` mediumtext NOT NULL,
  `notations` text DEFAULT NULL,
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
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `fingerprint` varchar(64) NOT NULL,
  `label` varchar(255) NOT NULL DEFAULT '',
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_openpgp_trust_anchors_fp` (`fingerprint`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_trust_policies
CREATE TABLE IF NOT EXISTS `openpgp_trust_policies` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `min_signers` int unsigned NOT NULL DEFAULT 1,
  `max_hops` int unsigned NOT NULL DEFAULT 2,
  `require_two_hop_verification` tinyint(1) NOT NULL DEFAULT 1,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_wot_access_log
CREATE TABLE IF NOT EXISTS `openpgp_wot_access_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `pid` bigint unsigned NOT NULL,
  `allowed` tinyint(1) NOT NULL,
  `trust_level` varchar(32) NOT NULL,
  `trust_path` text NOT NULL,
  `supervisor` varchar(64) DEFAULT NULL,
  `reason` varchar(255) NOT NULL,
  `break_glass` tinyint(1) NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_wot_access_log_user` (`user_id`),
  KEY `idx_openpgp_wot_access_log_pid` (`pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_wot_patient_grants
CREATE TABLE IF NOT EXISTS `openpgp_wot_patient_grants` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `pid` bigint unsigned NOT NULL,
  `granted_by` bigint unsigned NOT NULL,
  `reason` varchar(255) NOT NULL DEFAULT '',
  `expires_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_wot_grants_user_pid` (`user_id`, `pid`)
) ENGINE=InnoDB;
#EndIf

#IfNotTable openpgp_break_glass
CREATE TABLE IF NOT EXISTS `openpgp_break_glass` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `pid` bigint unsigned NOT NULL,
  `reason` varchar(255) NOT NULL,
  `flagged_for_review` tinyint(1) NOT NULL DEFAULT 1,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_openpgp_break_glass_user_pid` (`user_id`, `pid`)
) ENGINE=InnoDB;
#EndIf
