--
-- OpenPGP module upgrade: encrypted secret material for server-mode signing
--
-- @package   OpenEMR
-- @link      https://www.open-emr.org
-- @author    Supermagnum <krbjhvee@online.no>
-- @copyright Copyright (c) 2026 Supermagnum
-- @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
--

#IfMissingColumn openpgp_keys armored_secret_encrypted
ALTER TABLE `openpgp_keys`
  ADD `armored_secret_encrypted` mediumtext DEFAULT NULL COMMENT 'CryptoGen-encrypted secret key; site/user server-mode only';
#EndIf

#IfMissingColumn openpgp_keys passphrase_encrypted
ALTER TABLE `openpgp_keys`
  ADD `passphrase_encrypted` text DEFAULT NULL COMMENT 'CryptoGen-encrypted passphrase; never logged';
#EndIf
