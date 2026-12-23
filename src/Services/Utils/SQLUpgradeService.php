<?php

/**
 * SQLUpgradeService used for upgrading the database for the entire system as well as individual modules to install
 * and upgrade their SQL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Teny <teny@zhservices.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2008-2012 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Utils;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\Audit\AuditTableWriteGuard;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\SQLUpgradeEvent;
use OpenEMR\Services\PatientReview\ReviewQueueFactory;
use OpenEMR\Services\Utils\Interfaces\ISQLUpgradeService;
use OpenEMR\Services\VersionService;

class SQLUpgradeService implements ISQLUpgradeService
{
    const CARE_TEAMS_V1_MIGRATION_VERSION = 529;
    private $renderOutputToScreen = true;
    private $throwExceptionOnError = false;
    private $outputBuffer = [];
    private int $failureCount = 0;

    public function __construct()
    {
        $this->renderOutputToScreen = true;
        $this->throwExceptionOnError = false;
    }

    public function isRenderOutputToScreen(): bool
    {
        return $this->renderOutputToScreen;
    }

    public function setRenderOutputToScreen(bool $renderOutputToScreen): SQLUpgradeService
    {
        $this->renderOutputToScreen = $renderOutputToScreen;
        return $this;
    }

    public function getRenderOutputBuffer(): array
    {
        return $this->outputBuffer;
    }

    public function isThrowExceptionOnError(): bool
    {
        return $this->throwExceptionOnError;
    }

    public function setThrowExceptionOnError(bool $throwExceptionOnError): SQLUpgradeService
    {
        $this->throwExceptionOnError = $throwExceptionOnError;
        return $this;
    }

    /**
     * Statements that failed across every file this instance has run.
     * Upgrading continues past a failure unless exceptions are on.
     */
    public function getFailureCount(): int
    {
        return $this->failureCount;
    }

    private function flush(): void
    {
        if ($this->isRenderOutputToScreen()) {
            flush();
        }
    }

    private function echo(string $msg): void
    {
        if ($this->isRenderOutputToScreen()) {
            echo $msg;
        } else {
            $this->outputBuffer[] = $msg;
        }
    }

    /**
     * Upgrade or patch the database with a selected upgrade/patch file.
     *
     * The following "functions" within the selected file will be processed:
     *
     * #IfNotTable
     *   argument: table_name
     *   behavior: if the table_name does not exist,  the block will be executed
     *
     * #IfTable
     *   argument: table_name
     *   behavior: if the table_name does exist, the block will be executed
     *
     * #IfColumn
     *   arguments: table_name colname
     *   behavior:  if the table and column exist,  the block will be executed
     *
     * #IfMissingColumn
     *   arguments: table_name colname
     *   behavior:  if the table exists but the column does not,  the block will be executed
     *
     * #IfNotColumnType
     *   arguments: table_name colname value
     *   behavior:  If the table table_name does not have a column colname with a data type equal to value, then the block will be executed
     *
     * #IfNotColumnTypeDefault
     *   arguments: table_name colname value value2
     *   behavior:  If the table table_name does not have a column colname with a data type equal to value and a default equal to value2, then the block will be executed
     *
     * #IfNotRow
     *   arguments: table_name colname value
     *   behavior:  If the table table_name does not have a row where colname = value, the block will be executed.
     *
     * #IfNotRow2D
     *   arguments: table_name colname value colname2 value2
     *   behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2, the block will be executed.
     *
     * #IfNotRow3D
     *   arguments: table_name colname value colname2 value2 colname3 value3
     *   behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3, the block will be executed.
     *
     * #IfNotRow4D
     *   arguments: table_name colname value colname2 value2 colname3 value3 colname4 value4
     *   behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3 AND colname4 = value4, the block will be executed.
     *
     * #IfNotRow2Dx2
     *   desc:      This is a very specialized function to allow adding items to the list_options table to avoid both redundant option_id and title in each element.
     *   arguments: table_name colname value colname2 value2 colname3 value3
     *   behavior:  The block will be executed if both statements below are true:
     *              1) The table table_name does not have a row where colname = value AND colname2 = value2.
     *              2) The table table_name does not have a row where colname = value AND colname3 = value3.
     *
     * #IfRow
     *   arguments: table_name colname value
     *   behavior:  If the table table_name does have a row where colname = value, the block will be executed.
     *
     * #IfRow2D
     *   arguments: table_name colname value colname2 value2
     *   behavior:  If the table table_name does have a row where colname = value AND colname2 = value2, the block will be executed.
     *
     * #IfRow3D
     *   arguments: table_name colname value colname2 value2 colname3 value3
     *   behavior:  If the table table_name does have a row where colname = value AND colname2 = value2 AND colname3 = value3, the block will be executed.
     *
     * #IfIndex
     *   desc:      This function is most often used for dropping of indexes/keys.
     *   arguments: table_name colname
     *   behavior:  If the table and index exist the relevant statements are executed, otherwise not.
     *
     * #IfNotIndex
     *   desc:      This function will allow adding of indexes/keys.
     *   arguments: table_name colname
     *   behavior:  If the index does not exist, it will be created
     *
     * #IfNotMigrateClickOptions
     *   Custom function for the importing of the Clickoptions settings (if exist) from the codebase into the database
     *
     * #IfNotListOccupation
     * Custom function for creating Occupation List
     *
     * #IfNotListReaction
     * Custom function for creating Reaction List
     *
     * #IfNotWenoRx
     * Custom function for importing new drug data
     *
     * #IfTextNullFixNeeded
     *   desc: convert all text fields without default null to have default null.
     *   arguments: none
     *
     * #IfTableEngine
     *   desc:      Execute SQL if the table has been created with given engine specified.
     *   arguments: table_name engine
     *   behavior:  Use when engine conversion requires more than one ALTER TABLE
     *
     * #IfInnoDBMigrationNeeded
     *   desc: find all MyISAM tables and convert them to InnoDB.
     *   arguments: none
     *   behavior: can take a long time.
     *
     * #IfDocumentNamingNeeded
     *  desc: populate name field with document names.
     *  arguments: none
     *
     * #IfUpdateEditOptionsNeeded
     *  desc: Change Layout edit options.
     *  arguments: mode(add or remove) layout_form_id the_edit_option comma_seperated_list_of_field_ids
     *
     * #IfVitalsDatesNeeded
     *  desc: Change date from zeroes to date of vitals form creation.
     *  arguments: none
     *
     * #IfCareTeamsV1MigrationNeeded
     *  desc: Migrate care teams v1 data to care teams v2 structure.
     *  arguments: none
     *
     * #IfPatientReviewMigrationNeeded
     *  desc: Copy onsite_portal_activity rows not yet copied into the patient review queue tables.
     *  arguments: none
     *
     * #EndIf
     *   all blocks are terminated with a #EndIf statement.
     *
     * @param string $filename Sql upgrade/patch filename
     */
    public function upgradeFromSqlFile($filename, $path = '')
    {
        global $webserver_root;

        // let's fire off an event so people can listen if needed and handle any module upgrading, version checks,
        // or any manual processing that needs to occur.
        $globalsBag = OEGlobalsBag::getInstance();
        if ($globalsBag->hasKernel()) {
            $sqlUpgradeEvent = new SQLUpgradeEvent($filename, $path, $this);
            $globalsBag->getKernel()->getEventDispatcher()->dispatch($sqlUpgradeEvent, SQLUpgradeEvent::EVENT_UPGRADE_PRE);
        }

        $skip_msg = xlt("Skipping section");

        $this->flush();
        $this->echo("<p class='text-success'>" . xlt("Processing") . " " . $filename . "...</p>\n");

        $default_path = $webserver_root . "/sql";
        $fullname = ((!empty($path) && is_dir($path)) ? $path : $default_path) . "/$filename";
        $file_size = filesize($fullname);

        $fd = fopen($fullname, 'r');
        if ($fd == false) {
            $this->echo(xlt("ERROR. Could not open") . " " . $fullname . ".\n");
            $this->flush();
            return;
        }

        $query = "";
        $line = "";
        $skipping = false;
        $special = false;
        $trim = true;
        $progress = 0;
        while (($line = fgets($fd)) !== false) {
            $line = rtrim($line);

            $progress += strlen($line);

            if (preg_match('/^\s*--/', $line)) {
                continue;
            }

            if ($line == "") {
                continue;
            }

            if (empty(OEGlobalsBag::getInstance()->get('force_simple_sql_upgrade'))) {
                // this is skipped when running sql upgrade from command line
                $progress_stat = 100 - round((($file_size - $progress) / $file_size) * 100, 0);
                $progress_stat = $progress_stat > 100 ? 100 : $progress_stat;
                $this->echo("<script>processProgress = $progress_stat;progressStatus();</script>");
            }

            if (preg_match('/^#IfNotTable\s+(\S+)/', $line, $matches)) {
                $skipping = $this->tableExists($matches[1]);
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfTable\s+(\S+)/', $line, $matches)) {
                $skipping = !$this->tableExists($matches[1]);
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfColumn\s+(\S+)\s+(\S+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = !$this->columnExists($matches[1], $matches[2]);
                } else {
                    // If no such table then the column is deemed "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfMissingColumn\s+(\S+)\s+(\S+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->columnExists($matches[1], $matches[2]);
                } else {
                    // If no such table then the column is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotColumnTypeDefault\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                // This allows capturing a default setting that is not blank
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->columnHasTypeDefault($matches[1], $matches[2], $matches[3], $matches[4]);
                } else {
                    // If no such table then the column type is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotColumnTypeDefault\s+(\S+)\s+(\S+)\s+(\S+)/', $line, $matches)) {
                // This allows capturing a default setting that is blank
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->columnHasTypeDefault($matches[1], $matches[2], $matches[3], '');
                } else {
                    // If no such table then the column type is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotColumnType\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->columnHasType($matches[1], $matches[2], $matches[3]);
                } else {
                    // If no such table then the column type is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfIndex\s+(\S+)\s+(\S+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    // If no such index then skip.
                    $skipping = !$this->tableHasIndex($matches[1], $matches[2]);
                } else {
                    // If no such table then skip.
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotIndex\s+(\S+)\s+(\S+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->tableHasIndex($matches[1], $matches[2]);
                } else {
                    // If no such table then the index is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotRow\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->tableHasRow($matches[1], $matches[2], $matches[3]);
                } else {
                    // If no such table then the row is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotRow2D\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->tableHasRow2D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5]);
                } else {
                    // If no such table then the row is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotRow3D\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->tableHasRow3D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5], $matches[6], $matches[7]);
                } else {
                    // If no such table then the row is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotRow4D\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = $this->tableHasRow4D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5], $matches[6], $matches[7], $matches[8], $matches[9]);
                } else {
                    // If no such table then the row is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfNotRow2Dx2\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    // If either check exist, then will skip
                    $firstCheck = $this->tableHasRow2D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5]);
                    $secondCheck = $this->tableHasRow2D($matches[1], $matches[2], $matches[3], $matches[6], $matches[7]);
                    $skipping = $firstCheck || $secondCheck;
                } else {
                    // If no such table then the row is deemed not "missing".
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfRow2D\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = !($this->tableHasRow2D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5]));
                } else {
                    // If no such table then should skip.
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfRow3D\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = !($this->tableHasRow3D($matches[1], $matches[2], $matches[3], $matches[4], $matches[5], $matches[6], $matches[7]));
                } else {
                    // If no such table then should skip.
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfRowIsNull\s+(\S+)\s+(\S+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = !($this->tableHasRowNull($matches[1], $matches[2]));
                } else {
                    // If no such table then should skip.
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfRow\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                if ($this->tableExists($matches[1])) {
                    $skipping = !($this->tableHasRow($matches[1], $matches[2], $matches[3]));
                } else {
                    // If no such table then should skip.
                    $skipping = true;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfNotMigrateClickOptions')) {
                if ($this->tableExists("issue_types")) {
                    $skipping = true;
                } else {
                    // Create issue_types table and import the Issue Types and clickoptions settings from codebase into the database
                    $this->clickOptionsMigrate();
                    $skipping = false;
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfNotListOccupation')) {
                if (($this->listExists("Occupation")) || (!$this->columnExists('patient_data', 'occupation'))) {
                    $skipping = true;
                } else {
                    // Create Occupation list
                    $this->CreateOccupationList();
                    $skipping = false;
                    $this->echo("<p class='text-success'>Built Occupation List</p>\n");
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfNotListReaction')) {
                if (($this->listExists("reaction")) || (!$this->columnExists('lists', 'reaction'))) {
                    $skipping = true;
                } else {
                    // Create Reaction list
                    $this->CreateReactionList();
                    $skipping = false;
                    $this->echo("<p class='text-success'>Built Reaction List</p>\n");
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfNotListImmunizationManufacturer')) {
                if ($this->listExists("Immunization_Manufacturer")) {
                    $skipping = true;
                } else {
                    // Create Immunization Manufacturer list
                    $this->CreateImmunizationManufacturerList();
                    $skipping = false;
                    $this->echo("<p class='text-success'>Built Immunization Manufacturer List</p>\n");
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfNotWenoRx')) {
                if ($this->tableHasRow('erx_weno_drugs', "drug_id", '1008')) {
                    $skipping = true;
                } else {
                    // import drug data
                    $this->ImportDrugInformation();
                    $skipping = false;
                    $this->echo("<p class='text-success'>Imported eRx Weno Drug Data</p>\n");
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
                // convert all *text types to use default null setting
            } elseif (str_starts_with($line, '#IfTextNullFixNeeded')) {
                $items_to_convert = sqlStatement(
                    "SELECT col.`table_name` AS table_name, col.`column_name` AS column_name,
      col.`data_type` AS data_type, col.`column_comment` AS column_comment
      FROM `information_schema`.`columns` col INNER JOIN `information_schema`.`tables` tab
      ON tab.TABLE_CATALOG=col.TABLE_CATALOG AND tab.table_schema=col.table_schema AND tab.table_name=col.table_name
      WHERE col.`data_type` IN ('tinytext', 'text', 'mediumtext', 'longtext')
      AND col.is_nullable = 'NO' AND col.table_schema = ? AND tab.table_type = 'BASE TABLE'",
                    [$this->databaseName()]
                );
                $skipping = true;
                while ($item = sqlFetchArray($items_to_convert)) {
                    if (empty($item['table_name'])) {
                        continue;
                    }
                    if ($skipping) {
                        $skipping = false;
                        $this->echo('<p>Starting conversion of *TEXT types to use default NULL.</p>');
                        $this->flush_echo();
                    }
                    if (!empty($item['column_comment'])) {
                        $alter = "ALTER TABLE `" . add_escape_custom($item['table_name'])
                            . "` MODIFY `" . add_escape_custom($item['column_name']) . "` "
                            . add_escape_custom($item['data_type'])
                            . " COMMENT '" . add_escape_custom($item['column_comment']) . "'";
                    } else {
                        $alter = "ALTER TABLE `" . add_escape_custom($item['table_name'])
                            . "` MODIFY `" . add_escape_custom($item['column_name']) . "` "
                            . add_escape_custom($item['data_type']);
                    }
                    if (!$this->alterTextColumnForUpgrade($alter)) {
                        continue;
                    }
                    // If above query didn't work, then error will be outputted via the sqlStatement function.
                    $this->echo("<p class='text-success'>" . text($item['table_name']) . "."
                        . text($item['column_name']) . " sql column was successfully converted to "
                        . text($item['data_type']) . " with default NULL setting.</p>\n");
                    $this->flush_echo();
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfTableEngine\s+(\S+)\s+(MyISAM|InnoDB)/', $line, $matches)) {
                // perform special actions if table has specific engine
                $skipping = !$this->tableHasEngine($matches[1], $matches[2]);
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfInnoDBMigrationNeeded')) {
                // find MyISAM tables and attempt to convert them
                // tables that need to skip InnoDB migration (stay at MyISAM for now)
                $tables_skip_migration = ['form_eye_mag'];

                $tables_list = $this->getTablesList(['engine' => 'MyISAM']);

                $skipping = true;
                foreach ($tables_list as $t) {
                    if (empty($t)) {
                        continue;
                    }
                    if ($skipping) {
                        $skipping = false;
                        $this->echo('<p>Starting migration to InnoDB, please wait.</p>');
                        $this->flush_echo();
                    }

                    if (in_array($t, $tables_skip_migration)) {
                        printf('<p class="text-success">Table %s was purposefully skipped and NOT migrated to InnoDB.</p>', $t);
                        continue;
                    }

                    $res = $this->MigrateTableEngine($t, 'InnoDB');
                    if ($res) {
                        printf('<p class="text-success">Table %s migrated to InnoDB.</p>', $t);
                    } else {
                        $this->failureCount++;
                        printf('<p class="text-danger">Error migrating table %s to InnoDB</p>', $t);
                        error_log(sprintf('Error migrating table %s to InnoDB', errorLogEscape($t)));
                    }
                }

                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#ConvertLayoutProperties')) {
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                } else {
                    $this->echo("Converting layout properties ...<br />\n");
                    $this->flush_echo();
                    $this->convertLayoutProperties();
                }
            } elseif (str_starts_with($line, '#IfDocumentNamingNeeded')) {
                $emptyNames = sqlStatementNoLog("SELECT `id`, `url`, `name`, `couch_docid` FROM `documents` WHERE `name` = '' OR `name` IS NULL");
                if (sqlNumRows($emptyNames) > 0) {
                    $this->echo("<p>Converting document names.</p>\n");
                    $this->flush_echo();
                    while ($row = sqlFetchArray($emptyNames)) {
                        if (!empty($row['couch_docid'])) {
                            sqlStatementNoLog("UPDATE `documents` SET `name` = ? WHERE `id` = ?", [$row['url'], $row['id']]);
                        } else {
                            sqlStatementNoLog("UPDATE `documents` SET `name` = ? WHERE `id` = ?", [basename_international($row['url']), $row['id']]);
                        }
                    }
                    $this->echo("<p class='text-success'>Completed conversion of document names</p>\n");
                    $this->flush_echo();
                    $skipping = false;
                } else {
                    $skipping = true;
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (preg_match('/^#IfUpdateEditOptionsNeeded\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                $skipping = $this->updateLayoutEditOptions($matches[1], $matches[2], $matches[3], $matches[4]);
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfVitalsDatesNeeded')) {
                $emptyDates = sqlStatementNoLog("SELECT fv.id as vitals_id, f.date as new_date FROM form_vitals fv LEFT JOIN forms f on fv.id = f.form_id WHERE fv.date = '0000-00-00 00:00:00' AND f.form_name = 'Vitals'");
                if (sqlNumRows($emptyDates) > 0) {
                    $this->echo("<p>Converting empty vital dates.</p>\n");
                    $this->flush_echo();
                    while ($row = sqlFetchArray($emptyDates)) {
                        sqlStatementNoLog("UPDATE `form_vitals` SET `date` = ? WHERE `id` = ?", [$row['new_date'], $row['vitals_id']]);
                    }
                    $this->echo("<p class='text-success'>Completed conversion of empty vital dates</p>\n");
                    $this->flush_echo();
                    $skipping = false;
                } else {
                    $skipping = true;
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfMBOEncounterNeeded')) {
                $emptyMBOEncounters = sqlStatementNoLog("SELECT `pid` FROM `form_misc_billing_options` WHERE `encounter` IS NULL");
                if (sqlNumRows($emptyMBOEncounters) > 0) {
                    $this->echo("<p class='text-info'>Linking encounters to misc billing options forms.</p>\n");
                    $this->flush_echo();
                    $pids = [];
                    while ($mBORow = sqlFetchArray($emptyMBOEncounters)) {
                        $pids[] = $mBORow['pid'];
                    }
                    $batchSize = 100;
                    $pidChunks = array_chunk($pids, $batchSize);
                    try {
                        QueryUtils::startTransaction();
                        foreach ($pidChunks as $chunk) {
                            $encStatement = "SELECT `encounter` from `form_encounter` WHERE `pid` IN (" . implode(',', array_map(intval(...), $chunk)) . ")";
                            $encounters = sqlStatementNoLog($encStatement);

                            while ($row = sqlFetchArray($encounters)) {
                                $mboquery = sqlQueryNoLog("SELECT `fmbo`.`id` FROM `form_misc_billing_options` AS `fmbo`
                                INNER JOIN `forms` ON (`fmbo`.`id` = `forms`.`form_id`) WHERE
                                `forms`.`deleted` = 0 AND `forms`.`formdir` = 'misc_billing_options' AND
                                `forms`.`encounter` = ? ORDER BY `fmbo`.`id` DESC", [$row['encounter']]);
                                if (!empty($mboquery['id'])) {
                                    $formid = (int)$mboquery['id'];
                                    QueryUtils::sqlStatementThrowException("UPDATE `form_misc_billing_options` SET `encounter` = ? WHERE `id` = ? AND `encounter` IS NULL", [$row['encounter'], $formid], true);
                                }
                            }
                        }
                        QueryUtils::commitTransaction();
                        $this->echo("<p class='text-success'>Completed linking encounters to misc billing options forms.</p>\n");
                    } catch (\Throwable) {
                        QueryUtils::rollbackTransaction();
                        $this->failureCount++;
                        $this->echo("<p class='text-danger'>Failed linking encounters to misc billing options forms.</p>\n");
                    }
                    $this->flush_echo();
                    $skipping = false;
                } else {
                    $skipping = true;
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfEyeFormLaserCategoriesNeeded')) {
                $eyeFormCategoryParent = sqlQueryNoLog("SELECT `id`, `rght` FROM `categories` WHERE `name` = 'Eye Module'");
                $eyeFormAntSegLaser = sqlQueryNoLog("SELECT `id` FROM `categories` WHERE `name` = 'AntSeg Laser - Eye'");
                if (!empty($eyeFormCategoryParent) && empty($eyeFormAntSegLaser)) {
                    $this->echo("<p>Inserting eye module laser categories.</p>\n");
                    $this->flush_echo();
                    // update non eye form categories affected
                    sqlStatementNoLog("UPDATE `categories` SET `rght` = `rght` + 6 WHERE `rght` >= ?", [$eyeFormCategoryParent['rght']]);
                    sqlStatementNoLog("UPDATE `categories` SET `lft` = `lft` + 6 WHERE `lft` >= ?", [$eyeFormCategoryParent['rght']]);
                    // insert new eye form categories
                    sqlStatementNoLog(
                        "INSERT INTO `categories` (`id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`, `codes`) select (select MAX(id) from categories) + 1, 'AntSeg Laser - Eye', '', ?, ?, ?, 'patients|docs', ''",
                        [
                            $eyeFormCategoryParent['id'],
                            $eyeFormCategoryParent['rght'],
                            $eyeFormCategoryParent['rght'] + 1
                        ]
                    );
                    sqlStatementNoLog(
                        "INSERT INTO `categories` (`id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`, `codes`) select (select MAX(id) from categories) + 1, 'Retina Laser - Eye', '', ?, ?, ?, 'patients|docs', ''",
                        [
                            $eyeFormCategoryParent['id'],
                            $eyeFormCategoryParent['rght'] + 2,
                            $eyeFormCategoryParent['rght'] + 3
                        ]
                    );
                    sqlStatementNoLog(
                        "INSERT INTO `categories` (`id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`, `codes`) select (select MAX(id) from categories) + 1, 'Injections - Eye', '', ?, ?, ?, 'patients|docs', ''",
                        [
                            $eyeFormCategoryParent['id'],
                            $eyeFormCategoryParent['rght'] + 4,
                            $eyeFormCategoryParent['rght'] + 5
                        ]
                    );
                    // Resynchronize categories_seq after manually assigning category ids above.
                    // categories_seq is a single-row sequence table consumed by ADODB GenID()
                    // (see Tree.class.php). Historical upgrade data may have left multiple rows,
                    // so collapse to a single row holding the current max id. DELETE-then-INSERT
                    // is safe for 0, 1, or N starting rows and avoids the multi-row UPDATE that
                    // fatals on a duplicate PRIMARY KEY.
                    QueryUtils::fetchRecordsNoLog("DELETE FROM `categories_seq`");
                    QueryUtils::fetchRecordsNoLog("INSERT INTO `categories_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `categories`");
                    $this->echo("<p class='text-success'>Completed conversion of categories for eye form insertion.</p>\n");
                    $this->flush_echo();
                    $skipping = false;
                } else {
                    $skipping = true;
                }
                if ($skipping) {
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfCareTeamsV1MigrationNeeded')) {
                $sql = "SELECT COLUMN_COMMENT = 'Deprecated field, use care_team_member table instead' AS is_migrated
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'patient_data' AND COLUMN_NAME = 'care_team_status';";
                $is_migrated = QueryUtils::querySingleRow($sql)['is_migrated'];
                $is_version = $this->shouldExecuteVersionUpdate(self::CARE_TEAMS_V1_MIGRATION_VERSION);
                if (empty($is_migrated) && !empty($is_version)) {
                    $skipping = false;
                    $this->migrateCareTeamsV1ToV2();
                } else {
                    $skipping = true;
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#IfPatientReviewMigrationNeeded')) {
                $migrator = ReviewQueueFactory::portalActivityMigrator();
                if ($migrator->isNeeded()) {
                    $skipping = false;
                    $report = $migrator->migrate();
                    $this->echo("<p class='text-success'>" . xlt('Copied portal review activity to the review queue') . ': ' . text((string) $report->migrated) . "</p>\n");
                    if ($report->skipped !== [] || $report->failed !== [] || $report->unrecognised !== []) {
                        $this->echo("<p class='text-warning'>" . xlt('Some portal activity rows need attention; see the system log') . "</p>\n");
                    }
                    $this->flush_echo();
                } else {
                    $skipping = true;
                    $this->echo("<p class='text-success'>$skip_msg $line</p>\n");
                }
            } elseif (str_starts_with($line, '#EndIf')) {
                $skipping = false;
            }

            if (str_starts_with($line, '#SpecialSql')) {
                $special = true;
                $line = " ";
            } elseif (str_starts_with($line, '#EndSpecialSql')) {
                $special = false;
                $trim = false;
                $line = " ";
            } elseif (preg_match('/^\s*#/', $line)) {
                continue;
            }

            if ($skipping) {
                continue;
            }

            if ($special) {
                $query = $query . " " . $line;
                continue;
            }

            // Insert a space separator between concatenated lines so a
            // continuation line starting at column 0 cannot fuse with the
            // previous token (same bug class as #10935 in Installer). fgets()
            // is unbounded, so every call returns a complete logical line
            // and the separator is always safe to insert.
            if ($query !== "") {
                $query .= " ";
            }
            $query .= $line;

            if (str_ends_with(trim($query), ';')) {
                if ($trim) {
                    $query = rtrim($query, ';');
                } else {
                    $trim = true;
                }

                $this->flush_echo("$query<br />\n");
                try {
                    // if a statement returns 0 we need to still throw an exception as that is how the old query was
                    // structured and we don't want to be backwards compatible.
                    // ALTER on an audit table is the upgrade's job. The
                    // application connection refuses that statement.
                    $schemaChange = AuditTableWriteGuard::isUpgradeSchemaChange($query);
                    if ($schemaChange) {
                        $globalsBag->set('last_mysql_error', '');
                        $globalsBag->set('last_mysql_error_no', 0);
                    }
                    if (!QueryUtils::sqlStatementThrowException($query, [], $schemaChange)) {
                        if ($this->isThrowExceptionOnError()) {
                            $error = QueryUtils::getLastError();
                            throw new SqlQueryException(
                                sqlStatement: $query,
                                message: $error,
                                sqlError: $error,
                            );
                        }
                    }
                } catch (SqlQueryException $exception) {
                    $this->failureCount++;
                    $this->echo("<p class='text-danger'>The above statement failed: " .
                        $exception->sqlError . "<br />Upgrading will continue.<br /></p>\n");
                    $this->flush_echo();
                    if ($this->isThrowExceptionOnError()) {
                        throw $exception;
                    }
                }
                $query = '';
            }
        }

        $this->flush();

        // This file just ran DDL, so any schema memoized before now describes
        // the old shape. Cleared before the POST event so listeners -- which may
        // construct services -- read the post-upgrade schema.
        QueryUtils::clearSchemaCache();

        // let's fire off an event so people can listen if needed and handle any module upgrading, version checks,
        // or any manual processing that needs to occur.
        if ($globalsBag->hasKernel()) {
            $sqlUpgradeEvent = new SQLUpgradeEvent($filename, $path, $this);
            $globalsBag->getKernel()->getEventDispatcher()->dispatch($sqlUpgradeEvent, SQLUpgradeEvent::EVENT_UPGRADE_POST);
        }
    } // end function

    /**
     * An audit-table ALTER is the upgrade's job. Every other ALTER
     * still goes through the logged statement path.
     */
    private function alterTextColumnForUpgrade(string $sql): bool
    {
        $skipLog = AuditTableWriteGuard::isUpgradeSchemaChange($sql);
        if ($skipLog) {
            OEGlobalsBag::getInstance()->set('last_mysql_error', '');
            OEGlobalsBag::getInstance()->set('last_mysql_error_no', 0);
        }
        try {
            QueryUtils::sqlStatementThrowException($sql, [], $skipLog);
        } catch (SqlQueryException $exception) {
            $this->failureCount++;
            $this->echo("<p class='text-danger'>The above statement failed: "
                . $exception->sqlError . "<br />Upgrading will continue.<br /></p>\n");
            $this->flush_echo();
            if ($this->isThrowExceptionOnError()) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    public function flush_echo($string = '')
    {
        if (!$this->isRenderOutputToScreen()) {
            return;
        }

        if ($string) {
            echo $string;
        }
        // now flush to force browser to pay attention.
        if (empty(OEGlobalsBag::getInstance()->get('force_simple_sql_upgrade'))) {
            // this is skipped when running sql upgrade from command line
            echo str_pad('', 4096) . "\n";
        }
        ob_flush();
        flush();
    }

    /**
     * Return the name of the OpenEMR database.
     *
     * @return string
     */
    private function databaseName()
    {
        $row = sqlQuery("SELECT database() AS dbname");
        return $row['dbname'];
    }


    /**
     * Backtick-quote a table or column name taken from a directive, so a
     * reserved word (MySQL 8 reserves `function`, for one) still parses.
     * A name the directive already wrapped in backticks is used as written.
     */
    private function quoteIdentifier(string $name): string
    {
        if (strlen($name) > 2 && str_starts_with($name, '`') && str_ends_with($name, '`')) {
            return $name;
        }

        return '`' . str_replace('`', '``', $name) . '`';
    }


    // SHOW ... LIKE takes only a literal pattern, so these checks bind through
    // information_schema or a SHOW ... WHERE clause instead.
    private function tableExists(string $tblname): bool
    {
        // information_schema compares names case-insensitively on MariaDB, so
        // also match the bytes where the server keeps table names case-sensitive.
        $sql = <<<'SQL'
            SELECT 1 FROM information_schema.tables
            WHERE
                table_schema = DATABASE() AND table_name LIKE ?
                AND (@@lower_case_table_names <> 0 OR CAST(table_name AS BINARY) LIKE ?)
            LIMIT 1
            SQL;
        return QueryUtils::fetchRecords($sql, [$tblname, $tblname]) !== [];
    }


    private function columnExists(string $tblname, string $colname): bool
    {
        return QueryUtils::fetchRecords('SHOW COLUMNS FROM ' . $this->quoteIdentifier($tblname) . ' WHERE `Field` LIKE ?', [$colname]) !== [];
    }


    /**
     * Check if a Sql column has a certain type. A missing column counts as a match.
     */
    private function columnHasType(string $tblname, string $colname, string $coltype): bool
    {
        $rows = QueryUtils::fetchRecords('SHOW COLUMNS FROM ' . $this->quoteIdentifier($tblname) . ' WHERE `Field` LIKE ?', [$colname]);
        if ($rows === []) {
            return true;
        }

        $type = $rows[0]['Type'] ?? null;
        return is_string($type) && strcasecmp($type, $coltype) === 0;
    }


    /**
     * Check if a Sql column has a certain type and default. A missing column counts as a match.
     *
     * @param string $coldefault `NULL` for a NULL default, '' for a blank one
     */
    private function columnHasTypeDefault(string $tblname, string $colname, string $coltype, string $coldefault): bool
    {
        $showColumn = 'SHOW COLUMNS FROM ' . $this->quoteIdentifier($tblname) . ' WHERE `Field` = ?';
        $rows = QueryUtils::fetchRecords($showColumn, [$colname]);
        if ($rows === []) {
            return true;
        }

        $type = $rows[0]['Type'] ?? null;
        if (!is_string($type) || strcasecmp($type, $coltype) !== 0) {
            return false;
        }

        if ($coldefault === 'NULL') {
            return QueryUtils::fetchRecords($showColumn . ' AND `Default` IS NULL', [$colname]) !== [];
        }

        if ($coldefault === '') {
            return QueryUtils::fetchRecords($showColumn . ' AND `Default` = ?', [$colname, '']) !== [];
        }

        $default = $rows[0]['Default'] ?? null;
        return is_string($default) && strcasecmp($default, $coldefault) === 0;
    }


    private function tableHasRowNull(string $tblname, string $colname): bool
    {
        $sql = 'SELECT 1 FROM ' . $this->quoteIdentifier($tblname)
            . ' WHERE ' . $this->quoteIdentifier($colname) . ' IS NULL LIMIT 1';
        return QueryUtils::fetchRecords($sql) !== [];
    }


    private function tableHasRow(string $tblname, string $colname, string $value): bool
    {
        return $this->tableHasRowLike($tblname, [[$colname, $value]]);
    }


    private function tableHasRow2D(string $tblname, string $colname, string $value, string $colname2, string $value2): bool
    {
        return $this->tableHasRowLike($tblname, [[$colname, $value], [$colname2, $value2]]);
    }


    private function tableHasRow3D(string $tblname, string $colname, string $value, string $colname2, string $value2, string $colname3, string $value3): bool
    {
        return $this->tableHasRowLike($tblname, [[$colname, $value], [$colname2, $value2], [$colname3, $value3]]);
    }


    private function tableHasRow4D(string $tblname, string $colname, string $value, string $colname2, string $value2, string $colname3, string $value3, string $colname4, string $value4): bool
    {
        return $this->tableHasRowLike($tblname, [[$colname, $value], [$colname2, $value2], [$colname3, $value3], [$colname4, $value4]]);
    }


    /**
     * Check for a row in which every column matches its LIKE pattern.
     *
     * @param non-empty-list<array{string, string}> $conditions column name and LIKE pattern pairs
     */
    private function tableHasRowLike(string $tblname, array $conditions): bool
    {
        $where = [];
        $binds = [];
        foreach ($conditions as [$colname, $pattern]) {
            $where[] = $this->quoteIdentifier($colname) . ' LIKE ?';
            $binds[] = $pattern;
        }

        $sql = 'SELECT 1 FROM ' . $this->quoteIdentifier($tblname)
            . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
        return QueryUtils::fetchRecords($sql, $binds) !== [];
    }


    private function tableHasIndex(string $tblname, string $indexName): bool
    {
        return QueryUtils::fetchRecords('SHOW INDEX FROM ' . $this->quoteIdentifier($tblname) . ' WHERE `Key_name` = ?', [$indexName]) !== [];
    }

    /**
     * Check if a table has a certain engine
     *
     * @param string $tblname database table Name
     * @param string $engine  engine name ( myisam, memory, innodb )...
     * @return bool true if the table has been created using specified engine
     */
    private function tableHasEngine(string $tblname, string $engine): bool
    {
        $row = sqlQuery('SELECT 1 FROM information_schema.tables WHERE table_name=? AND engine=? AND table_type="BASE TABLE"', [$tblname, $engine]);
        return is_array($row);
    }

    /**
     * Check if a list exists.
     *
     * @param string $option_id Sql List Option ID
     * @return bool returns true if the list exists
     */
    private function listExists(string $option_id): bool
    {
        $row = sqlQuery("SELECT * FROM list_options WHERE list_id = 'lists' AND option_id = ?", [$option_id]);
        return !empty($row);
    }


    /**
     * Function to migrate the Clickoptions settings (if exist) from the codebase into the database.
     *  Note this function is only run once in the sql upgrade script (from 4.1.1 to 4.1.2) if the
     *  issue_types sql table does not exist.
     */
    private function clickOptionsMigrate(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $site_id = (string) $session->get('site_id');
        // If the clickoptions.txt file exist, then import it.
        if (file_exists(__DIR__ . "/../sites/{$site_id}/clickoptions.txt")) {
            $file_handle = fopen(__DIR__ . "/../sites/{$site_id}/clickoptions.txt", "rb");
            $seq = 10;
            $prev = '';
            $this->echo("Importing clickoption setting<br />");
            while (!feof($file_handle)) {
                $line_of_text = fgets($file_handle);
                if ($line_of_text === false || $line_of_text === "") {
                    continue;
                }

                if (str_starts_with($line_of_text, '#')) {
                    continue;
                }

                $parts = explode('::', $line_of_text);
                $parts[0] = trim(str_replace("\r\n", "", $parts[0]));
                $parts[1] = trim(str_replace("\r\n", "", $parts[1]));
                if ($parts[0] != $prev) {
                    $sql1 = "INSERT INTO list_options (`list_id`,`option_id`,`title`) VALUES (?,?,?)";
                    sqlStatement($sql1, ['lists', $parts[0] . '_issue_list', ucwords(str_replace("_", " ", $parts[0])) . ' Issue List']);
                    $seq = 10;
                }

                $sql2 = "INSERT INTO list_options (`list_id`,`option_id`,`title`,`seq`) VALUES (?,?,?,?)";
                sqlStatement($sql2, [$parts[0] . '_issue_list', $parts[1], $parts[1], $seq]);
                $seq += 10;
                $prev = $parts[0];
            }

            fclose($file_handle);
        }
    }


    /**
     * Function to create list Occupation.
     * Note this function is only run once in the sql upgrade script  if the list Occupation does not exist
     */
    private function CreateOccupationList(): void
    {
        $res = sqlStatement("SELECT DISTINCT occupation FROM patient_data WHERE occupation <> ''");
        $records = [];
        while ($row = sqlFetchArray($res)) {
            $records[] = $row['occupation'];
        }

        sqlStatement("INSERT INTO list_options (list_id, option_id, title) VALUES('lists', 'Occupation', 'Occupation')");
        if (count($records) > 0) {
            $seq = 0;
            foreach ($records as $value) {
                sqlStatement("INSERT INTO list_options ( list_id, option_id, title, seq) VALUES ('Occupation', ?, ?, ?)", [$value, $value, ($seq + 10)]);
                $seq += 10;
            }
        }
    }


    /**
     * Function to create list reaction.
     * Note this function is only run once in the sql upgrade script  if the list reaction does not exist
     */
    private function CreateReactionList(): void
    {
        $res = sqlStatement("SELECT DISTINCT reaction FROM lists WHERE reaction <> ''");
        $records = [];
        while ($row = sqlFetchArray($res)) {
            $records[] = $row['reaction'];
        }

        sqlStatement("INSERT INTO list_options (list_id, option_id, title) VALUES('lists', 'reaction', 'Reaction')");
        if (count($records) > 0) {
            $seq = 0;
            foreach ($records as $value) {
                sqlStatement("INSERT INTO list_options ( list_id, option_id, title, seq) VALUES ('reaction', ?, ?, ?)", [$value, $value, ($seq + 10)]);
                $seq += 10;
            }
        }
    }

    /*
    * Function to add existing values in the immunization table to the new immunization manufacturer list
    * This function will be executed always, but only missing values will ne inserted to the list
    */
    private function CreateImmunizationManufacturerList(): void
    {
        $res = sqlStatement("SELECT DISTINCT manufacturer FROM immunizations WHERE manufacturer <> ''");
        $records = [];
        while ($row = sqlFetchArray($res)) {
            $records[] = $row['manufacturer'];
        }

        sqlStatement("INSERT INTO list_options (list_id, option_id, title) VALUES ('lists','Immunization_Manufacturer','Immunization Manufacturer')");
        if (count($records) > 0) {
            $seq = 0;
            foreach ($records as $value) {
                sqlStatement("INSERT INTO list_options ( list_id, option_id, title, seq) VALUES ('Immunization_Manufacturer', ?, ?, ?)", [$value, $value, ($seq + 10)]);
                $seq += 10;
            }
        }
    }


    /*
     *  This function is to populate the weno drug table if the feature is enabled before upgrade.
     */
    private function ImportDrugInformation(): void
    {
        if (OEGlobalsBag::getInstance()->get('weno_rx_enable') ?? false) {
            $drugs = file_get_contents('contrib/weno/erx_weno_drugs.sql');
            $drugsArray = preg_split('/;\R/', $drugs);

            // Batching the inserts into one transaction drastically speeds up import with InnoDB
            QueryUtils::inTransaction(function () use ($drugsArray): void {
                foreach ($drugsArray as $drug) {
                    if (empty($drug)) {
                        continue;
                    }
                    sqlStatementNoLog($drug);
                }
            });
        }
    }


    /**
     * Request to information_schema
     *
     * @param array $arg possible arguments: engine, table_name
     * @return array<string, string> table names, keyed by table name
     */
    private function getTablesList(array $arg = []): array
    {
        $binds = [$this->databaseName()];
        $sql = 'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = "BASE TABLE"';

        if (!empty($arg['engine'])) {
            $binds[] = $arg['engine'];
            $sql .= ' AND engine=?';
        }

        if (!empty($arg['table_name'])) {
            $binds[] = $arg['table_name'];
            $sql .= ' AND table_name=?';
        }

        $res = sqlStatement($sql, $binds);

        $records = [];
        while ($row = sqlFetchArray($res)) {
            $records[$row['table_name']] = $row['table_name'];
        }

        return $records;
    }


    /**
     * Convert table engine.
     *
     * @param string $table
     * @param string $engine has to be set to InnoDB 8-7-24
     *                       ADODB will fail if there was an error during conversion
     */
    private function MigrateTableEngine($table, string $engine): bool
    {
        if ($engine !== "InnoDB") {
            return false;
        }

        $r = sqlStatement('ALTER TABLE `' . $table . '` ENGINE=InnoDB');

        return true;
    }


    private function convertLayoutProperties(): void
    {
        $res = sqlStatement("SELECT DISTINCT form_id FROM layout_options ORDER BY form_id");
        while ($row = sqlFetchArray($res)) {
            $form_id = (string)$row['form_id'];
            $props = [
                'title' => 'Unknown',
                'mapping' => 'Core',
                'notes' => '',
                'activity' => '1',
                'option_value' => '0',
            ];
            if (str_starts_with($form_id, 'LBF')) {
                $props = sqlQuery(
                    "SELECT title, mapping, notes, activity, option_value FROM list_options WHERE list_id = 'lbfnames' AND option_id = ?",
                    [$form_id]
                );
                if (empty($props)) {
                    continue;
                }
                if (empty($props['mapping'])) {
                    $props['mapping'] = 'Clinical';
                }
            } elseif (str_starts_with($form_id, 'LBT')) {
                $props = sqlQuery(
                    "SELECT title, mapping, notes, activity, option_value FROM list_options WHERE list_id = 'transactions' AND option_id = ?",
                    [$form_id]
                );
                if (empty($props)) {
                    continue;
                }
                if (empty($props['mapping'])) {
                    $props['mapping'] = 'Transactions';
                }
            } elseif ($form_id === 'DEM') {
                $props['title'] = 'Demographics';
            } elseif ($form_id === 'HIS') {
                $props['title'] = 'History';
            } elseif ($form_id === 'FACUSR') {
                $props['title'] = 'Facility Specific User Information';
            } elseif ($form_id === 'CON') {
                $props['title'] = 'Contraception Issues';
            } elseif ($form_id === 'GCA') {
                $props['title'] = 'Abortion Issues';
            } elseif ($form_id === 'SRH') {
                $props['title'] = 'IPPF SRH Data';
            }

            $query = "INSERT INTO layout_group_properties SET " .
                "grp_form_id = ?, " .
                "grp_group_id = '', " .
                "grp_title = ?, " .
                "grp_mapping = ?, " .
                "grp_activity = ?, " .
                "grp_repeats = ?";
            $sqlvars = [$form_id, $props['title'], $props['mapping'], $props['activity'], $props['option_value']];
            if ($props['notes']) {
                $jobj = json_decode((string)$props['notes'], true);
                if (isset($jobj['columns'])) {
                    $query .= ", grp_columns = ?";
                    $sqlvars[] = $jobj['columns'];
                }
                if (isset($jobj['size'])) {
                    $query .= ", grp_size = ?";
                    $sqlvars[] = $jobj['size'];
                }
                if (isset($jobj['issue'])) {
                    $query .= ", grp_issue_type = ?";
                    $sqlvars[] = $jobj['issue'];
                }
                if (isset($jobj['aco'])) {
                    $query .= ", grp_aco_spec = ?";
                    $sqlvars[] = $jobj['aco'];
                }
                if (isset($jobj['services'])) {
                    $query .= ", grp_services = ?";
                    // if present but empty, means all services
                    $sqlvars[] = $jobj['services'] ?: '*';
                }
                if (isset($jobj['products'])) {
                    $query .= ", grp_products = ?";
                    // if present but empty, means all products
                    $sqlvars[] = $jobj['products'] ?: '*';
                }
                if (isset($jobj['diags'])) {
                    $query .= ", grp_diags = ?";
                    // if present but empty, means all diags
                    $sqlvars[] = $jobj['diags'] ?: '*';
                }
            }
            sqlStatement($query, $sqlvars);

            $gres = sqlStatement(
                "SELECT DISTINCT group_name FROM layout_options WHERE form_id = ? ORDER BY group_name",
                [$form_id]
            );

            // For each group within this layout...
            while ($grow = sqlFetchArray($gres)) {
                $group_name = $grow['group_name'];
                $group_id = '';
                $title = '';
                $a = explode('|', (string)$group_name);
                foreach ($a as $tmp) {
                    $group_id .= substr($tmp, 0, 1);
                    $title = substr($tmp, 1);
                }
                sqlStatement(
                    "UPDATE layout_options SET group_id = ? WHERE form_id = ? AND group_name = ?",
                    [$group_id, $form_id, $group_name]
                );
                $query = "INSERT IGNORE INTO layout_group_properties SET " .
                    "grp_form_id = ?, " .
                    "grp_group_id = ?, " .
                    "grp_title = '" . add_escape_custom($title) . "'";
                // grp_title not using $sqlvars because of a bug causing '' to become '0'.
                $sqlvars = [$form_id, $group_id];
                /****************************************************************
                if ($props['notes']) {
                if (isset($jobj['columns'])) {
                $query .= ", grp_columns = ?";
                $sqlvars[] = $jobj['columns'];
                }
                if (isset($jobj['size'])) {
                $query .= ", grp_size = ?";
                $sqlvars[] = $jobj['size'];
                }
                }
                 ****************************************************************/
                // $this->echo($query); foreach ($sqlvars as $tmp) $this->echo(" '$tmp'"); $this->echo("<br />\n"); // debugging
                sqlStatement($query, $sqlvars);
            } // end group
        } // end form
    }

    private function updateLayoutEditOptions(string $mode, string $form_id, string $add_option, string $values): bool
    {
        $flag = true;
        $subject = explode(',', str_replace(' ', '', $values));
        if (empty($subject)) {
            $this->echo("<p class='text-danger'>Missing field ids for update " . text($mode) . ".</p>");
            return true;
        }
        $sql = "SELECT `field_id`, `edit_options`, `seq` FROM `layout_options` WHERE `form_id` = ? ";
        $result = sqlStatementNoLog($sql, [$form_id]);
        if (empty(sqlNumRows($result))) {
            $this->echo("<p class='text-danger'>No results returned for " . text($form_id) . ".</p>");
            return true;
        }

        $flag = QueryUtils::inTransaction(function () use ($result, $subject, $mode, $add_option, $form_id, $flag): bool {
            try {
                while ($row = sqlFetchArray($result)) {
                    if (in_array($row['field_id'], $subject)) {
                        $options = (json_decode((string)$row['edit_options'], true)) ?? [];
                        if (!in_array($add_option, $options) && stripos($mode, 'add') !== false) {
                            $options[] = $add_option;
                        } elseif (in_array($add_option, $options) && stripos($mode, 'remove') !== false) {
                            $key = array_search($add_option, $options);
                            unset($options[$key]);
                        } else {
                            continue;
                        }
                        if ($flag) {
                            // just show this prior first change (so will be not shown if this is "skipped")
                            $this->echo("<p class='text-success'>Start Layouts Edit Options " . text($mode) . " " . text($add_option) . " update.</p>");
                        }
                        $new_options = json_encode($options);
                        $update_sql = "UPDATE `layout_options` SET `edit_options` = ? WHERE `form_id` = ? AND `field_id` = ? AND `seq` = ? ";
                        $this->echo('Setting new edit options ' . text($row['field_id']) . ' to ' . text($new_options) . "<br />");
                        sqlStatementNoLog($update_sql, [$new_options, $form_id, $row['field_id'], $row['seq']]);
                        $flag = false;
                    }
                }
            } catch (SqlQueryException $e) {
                $this->failureCount++;
                $this->echo("<p class='text-danger'>The above statement failed: " .
                    text($e->sqlError) . "<br />Upgrading will continue.<br /></p>\n");
                $this->flush_echo();
                if ($this->isThrowExceptionOnError()) {
                    throw $e;
                }
            }

            return $flag;
        });

        if (!$flag) {
            // so will be not shown if this is "skipped"
            $this->echo("<p class='text-success'>Layout Edit Options " . text($mode) . " " . text($add_option) . " done.</p><br />");
            $this->flush_echo();
        }

        return $flag;
    }

    private function shouldExecuteVersionUpdate(int $versionToCheck): bool
    {
        $currentDbVersion = $this->getCurrentDBVersion();
        return $currentDbVersion <= $versionToCheck;
    }

    protected function getCurrentDBVersion(): int
    {
        $versionService = new VersionService();
        $versionRecord = $versionService->fetch();
        return $versionRecord['v_database'];
    }

    protected function migrateCareTeamsV1ToV2()
    {
        // we need to grab all of our uuid mappings
        $this->echo("<p>Migrating Care Teams v1 data to Care Teams v2 data.</p>\n");
        $this->flush_echo();

        // we need to grab all of the uuid mappings for care team and join them with patient_data
        $committed = false;
        try {
            QueryUtils::startTransaction();
            $fromClause = "FROM patient_data pd
                LEFT JOIN uuid_mapping um ON um.target_uuid = pd.uuid AND um.resource='CareTeam'
                WHERE (pd.care_team_provider != '' AND pd.care_team_provider IS NOT NULL) OR (pd.care_team_facility != '' AND pd.care_team_facility IS NOT NULL)";

            $sql = "
                SELECT pd.pid, pd.care_team_provider, pd.care_team_facility, IFNULL(pd.care_team_status, 'active') AS care_team_status,
                um.uuid AS care_team_uuid, pd.last_updated, pd.created_by, pd.updated_by " . $fromClause;
            $records = QueryUtils::fetchRecords($sql, [], true);
            $this->createCareTeamRecordsList($records);
            $this->cleanupCareTeamUUIDMappingsForPatientData();

            // now do patient history
            $fromClause = "FROM patient_history ph
                LEFT JOIN uuid_mapping um ON um.target_uuid = ph.uuid AND um.resource='CareTeam' AND um.`table` = 'patient_data'
                WHERE (ph.care_team_provider != '' AND ph.care_team_provider IS NOT NULL) OR (ph.care_team_facility != '' AND ph.care_team_facility IS NOT NULL)";
            $sql = "
                SELECT ph.pid, ph.care_team_provider, ph.care_team_facility, 'inactive' AS care_team_status,
                um.uuid AS care_team_uuid, ph.date AS last_updated, ph.created_by, ph.created_by AS updated_by
            " . $fromClause;
            $records = QueryUtils::fetchRecords($sql, [], true);
            $this->createCareTeamRecordsList($records);
            $this->cleanupCareTeamUUIDMappingsForPatientHistory();
            QueryUtils::commitTransaction();
            $committed = true;
        } catch (\Throwable $exception) {
            $this->failureCount++;
            $this->echo("<p class='text-danger'>Care Teams v1 to v2 migration failed: " .
                text($exception->getMessage()) . "<br />Upgrading will continue.<br /></p>\n");
            $this->flush_echo();
            if ($this->isThrowExceptionOnError()) {
                throw $exception;
            }
        } finally {
            // we let errors percolate up
            if (!$committed) {
                QueryUtils::rollbackTransaction();
            }
        }
    }

    protected function getCareTeamForRecord(array $record): array
    {
        $uuid = $record['care_team_uuid'] ?? UuidRegistry::getRegistryForTable('care_teams')->createUuid();
        $careTeam = [
            'uuid' => $uuid
            , 'pid' => $record['pid']
            , 'status' => $record['care_team_status'] ?? 'active'
            , 'team_name' => xl("Care Team")
            , 'note' => xl("Migrated from Care Teams v1 data.")
            , 'date_created' => $record['last_updated']
            , 'created_by' => $record['created_by']
            , 'updated_by' => $record['updated_by']
        ];
        $providers = explode("|", $record['care_team_provider'] ?? '');
        $facilities = explode("|", $record['care_team_facility'] ?? '');
        $facilitiesIds = array_filter(array_map(intval(...), $facilities));
        foreach ($providers as $providerId) {
            // skip invalid provider ids
            if (intval($providerId) <= 0) {
                continue;
            }
            $userRoleFacilities = QueryUtils::fetchRecords("SELECT fui.facility_id AS role_facility_id, "
                . " u.facility_id FROM users u LEFT JOIN facility_user_ids fui ON fui.uid = u.id WHERE (fui.id IS NULL OR fui.field_id='provider_id') AND u.id = ? ", [$providerId]);
            $userRoleFacilityIds = array_map(static fn($item): int => intval($item['role_facility_id'] ?? $item['facility_id']), $userRoleFacilities);
            if (!empty($facilitiesIds)) {
                // intersect user role facilities with care team facilities
                $facilitiesIds = array_values(array_intersect($facilitiesIds, $userRoleFacilityIds));
            } else {
                // assign all user role facilities to care team facilities
                $facilitiesIds = $userRoleFacilityIds;
            }
            $provider = [
                'user_id' => $providerId,
                'role' => 'healthcare_professional', // we didn't track role before so we default them to healthcare professional
                'facility_id' => null,
            ];
            if (!empty($facilitiesIds)) {
                foreach ($facilitiesIds as $facility) {
                    $provider = [
                        'user_id' => $providerId,
                        'role' => 'healthcare_professional', // we didn't track role before so we default them to healthcare professional
                        'facility_id' => $facility
                    ];
                    $careTeam['providers'][] = $provider;
                }
            } else {
                $careTeam['providers'][] = $provider;
            }
        }
        return $careTeam;
    }

    protected function createCareTeamRecordsList(array $records)
    {
        foreach ($records as $record) {
            $careTeamRecord = $this->getCareTeamForRecord($record);
            $this->insertCareTeam($careTeamRecord);
        }
    }

    protected function insertCareTeam(array $careTeamRecord)
    {
        // first insert the care team
        $sql = "INSERT INTO care_teams (uuid, pid, status, team_name, note, date_created, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        $this->echo("<p>Inserting a Care Team.</p>\n");
        $careTeamId = QueryUtils::sqlInsert($sql, [
            $careTeamRecord['uuid'],
            $careTeamRecord['pid'],
            $careTeamRecord['status'],
            $careTeamRecord['team_name'],
            $careTeamRecord['note'],
            $careTeamRecord['date_created'],
            $careTeamRecord['created_by'],
            $careTeamRecord['updated_by'],
        ]);
        // now insert each provider
        if (!empty($careTeamRecord['providers'])) {
            foreach ($careTeamRecord['providers'] as $provider) {
                $sql = "INSERT INTO care_team_member (care_team_id, user_id, role, facility_id)
                    VALUES (?, ?, ?, ?)";
                QueryUtils::sqlStatementThrowException($sql, [
                    $careTeamId,
                    $provider['user_id'],
                    $provider['role'],
                    $provider['facility_id'],
                ], true);
            }
        }
    }

    private function cleanupCareTeamUUIDMappingsForPatientData(): void {
        // note these tables can have large amounts of data so we do this with a join to be efficient
        // query before used an IN clause and was timing out on slower machines
        $sql = <<<SQL
            UPDATE uuid_registry ur
            JOIN uuid_mapping um ON ur.uuid = um.uuid
            JOIN patient_data pd ON um.target_uuid = pd.uuid AND um.resource='CareTeam'
            SET ur.mapped=0
            WHERE (pd.care_team_provider != '' AND pd.care_team_provider IS NOT NULL)
            OR (pd.care_team_facility != '' AND pd.care_team_facility IS NOT NULL)
SQL;
        QueryUtils::sqlStatementThrowException($sql, [], true);
    }

    private function cleanupCareTeamUUIDMappingsForPatientHistory(): void {
        // note these tables can have large amounts of data so we do this with a join to be efficient
        // query before used an IN clause and was timing out on slower machines
        $sql = <<<SQL
            UPDATE uuid_registry ur
            JOIN uuid_mapping um ON ur.uuid = um.uuid
            JOIN patient_history ph ON um.target_uuid = ph.uuid AND um.resource='CareTeam'
            SET ur.mapped=0
            WHERE (ph.care_team_provider != '' AND ph.care_team_provider IS NOT NULL)
            OR (ph.care_team_facility != '' AND ph.care_team_facility IS NOT NULL)
SQL;
        QueryUtils::sqlStatementThrowException($sql, [], true);
    }
}
