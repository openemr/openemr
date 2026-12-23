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
