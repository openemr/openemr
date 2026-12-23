--
-- OpenPGP audit table purge (EXPLICIT ADMIN ACTION ONLY)
--
-- Destroys openpgp_keys, openpgp_signatures, and openpgp_transfers.
-- Do NOT run as part of normal module uninstall. Confirm with the site
-- administrator before executing; this is irreversible without a backup.
--
-- @package   OpenEMR
-- @link      https://www.open-emr.org
-- @author    Supermagnum <krbjhvee@online.no>
-- @copyright Copyright (c) 2026 Supermagnum
-- @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
--

#IfTable openpgp_transfers
DROP TABLE IF EXISTS `openpgp_transfers`;
#EndIf

#IfTable openpgp_signatures
DROP TABLE IF EXISTS `openpgp_signatures`;
#EndIf

#IfTable openpgp_keys
DROP TABLE IF EXISTS `openpgp_keys`;
#EndIf

#IfTable openpgp_break_glass
DROP TABLE IF EXISTS `openpgp_break_glass`;
#EndIf

#IfTable openpgp_wot_patient_grants
DROP TABLE IF EXISTS `openpgp_wot_patient_grants`;
#EndIf

#IfTable openpgp_wot_access_log
DROP TABLE IF EXISTS `openpgp_wot_access_log`;
#EndIf

#IfTable openpgp_trust_policies
DROP TABLE IF EXISTS `openpgp_trust_policies`;
#EndIf

#IfTable openpgp_trust_anchors
DROP TABLE IF EXISTS `openpgp_trust_anchors`;
#EndIf

#IfTable openpgp_key_signatures
DROP TABLE IF EXISTS `openpgp_key_signatures`;
#EndIf

#IfTable openpgp_audit_chain
DROP TABLE IF EXISTS `openpgp_audit_chain`;
#EndIf

#IfTable openpgp_sensitive_notes
DROP TABLE IF EXISTS `openpgp_sensitive_notes`;
#EndIf

#IfTable openpgp_webauthn_credentials
DROP TABLE IF EXISTS `openpgp_webauthn_credentials`;
#EndIf

#IfTable openpgp_login_challenges
DROP TABLE IF EXISTS `openpgp_login_challenges`;
#EndIf

#IfTable openpgp_user_security
DROP TABLE IF EXISTS `openpgp_user_security`;
#EndIf
