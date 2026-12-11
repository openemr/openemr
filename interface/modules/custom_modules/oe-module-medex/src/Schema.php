<?php

/**
 * MedEx Onboarding - the tables MedEx keeps in the OpenEMR database.
 *
 * OpenEMR no longer creates these; this module does, and only when they are missing. A practice that
 * used MedEx before upgrading OpenEMR already has them, with its history, and nothing here changes
 * or removes them. The definitions match the ones earlier OpenEMR releases installed, so the full
 * MedEx module and older OpenEMR versions read them as before.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

final class Schema
{
    /** @var list<string> */
    private const TABLES = ['medex_prefs', 'medex_outgoing', 'medex_icons'];

    /**
     * True when this OpenEMR has no built-in MedEx (library/MedEx was removed from core). Then nothing
     * can go back to legacy MedEx and the tables exist only because this module created them. Earlier
     * versions still run legacy MedEx from them. The file is the test, not a version number, so it
     * holds whichever release the removal ships in.
     */
    public static function legacyMedexRemoved(): bool
    {
        return !is_file(OEGlobalsBag::getInstance()->getProjectDir() . '/library/MedEx/API.php');
    }

    /** Remove the MedEx tables and everything in them (saved account, message history). */
    public static function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            QueryUtils::sqlStatementThrowException("DROP TABLE IF EXISTS `" . $table . "`", []);
        }
    }

    public static function ensureTables(): void
    {
        QueryUtils::sqlStatementThrowException("CREATE TABLE IF NOT EXISTS `medex_prefs` (
            `MedEx_id` int(11) DEFAULT '0',
            `ME_username` varchar(100) DEFAULT NULL,
            `ME_api_key` text,
            `ME_facilities` varchar(50) DEFAULT NULL,
            `ME_providers` varchar(100) DEFAULT NULL,
            `ME_hipaa_default_override` varchar(3) DEFAULT NULL,
            `PHONE_country_code` int(4) NOT NULL DEFAULT '1',
            `MSGS_default_yes` varchar(3) DEFAULT NULL,
            `POSTCARDS_local` varchar(3) DEFAULT NULL,
            `POSTCARDS_remote` varchar(3) DEFAULT NULL,
            `LABELS_local` varchar(3) DEFAULT NULL,
            `LABELS_choice` varchar(50) DEFAULT NULL,
            `combine_time` tinyint(4) DEFAULT NULL,
            `postcard_top` varchar(255) DEFAULT NULL,
            `status` text,
            `MedEx_lastupdated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `ME_username` (`ME_username`)
        ) ENGINE=InnoDB", []);
        QueryUtils::sqlStatementThrowException("CREATE TABLE IF NOT EXISTS `medex_outgoing` (
            `msg_uid` int(11) NOT NULL AUTO_INCREMENT,
            `msg_pid` int(11) NOT NULL,
            `msg_pc_eid` varchar(11) NOT NULL,
            `campaign_uid` int(11) NOT NULL DEFAULT '0',
            `msg_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `msg_type` varchar(50) NOT NULL,
            `msg_reply` varchar(50) DEFAULT NULL,
            `msg_extra_text` text,
            `medex_uid` int(11),
            PRIMARY KEY (`msg_uid`),
            UNIQUE KEY `msg_eid` (`msg_uid`,`msg_pc_eid`,`medex_uid`)
        ) ENGINE=InnoDB", []);
        QueryUtils::sqlStatementThrowException("CREATE TABLE IF NOT EXISTS `medex_icons` (
            `i_UID` int(11) NOT NULL AUTO_INCREMENT,
            `msg_type` varchar(50) NOT NULL,
            `msg_status` varchar(10) NOT NULL,
            `i_description` varchar(255),
            `i_html` text,
            `i_blob` longtext,
            PRIMARY KEY (`i_UID`)
        ) ENGINE=InnoDB", []);
    }
}
