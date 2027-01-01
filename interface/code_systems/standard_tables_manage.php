<?php

/**
 * This file implements the database load processing when loading external
 * database files into openEMR
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    (Mac) Kevin McAloon <mcaloon@patienthealthcareanalytics.com>
 * @author    Rohit Kumar <pandit.rohit@netsity.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2011 Phyaura, LLC <info@phyaura.com>
 * @copyright Copyright (c) 2012 Patient Healthcare Analytics, Inc.
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../interface/globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

// Ensure script doesn't time out
set_time_limit(0);

// Control access
if (!AclMain::aclCheckCore('admin', 'super')) {
    echo xlt('Not Authorized');
    exit;
}

$db = InputString::of(CurrentRequest::get()->query, 'db') ?? '0';
// Restrict $db to the known set of supported standardized tables. The value
// flows into filesystem paths (contrib/<db>, temporary_files_dir/<db>); an
// unconstrained value enables directory traversal in temp_dir_cleanup().
if (!in_array($db, ['ICD9', 'ICD10', 'RXNORM', 'SNOMED', 'CQM_VALUESET'], true)) {
    throw new BadRequestHttpException('Invalid database type');
}
$version = InputString::of(CurrentRequest::get()->query, 'version') ?? '0';
$rf = InputString::of(CurrentRequest::get()->query, 'rf') ?? '0';
$file_revision_date = InputString::of(CurrentRequest::get()->query, 'file_revision_date') ?? '0';
$file_checksum = InputString::of(CurrentRequest::get()->query, 'file_checksum') ?? '0';
$newInstall =   InputString::of(CurrentRequest::get()->query, 'newInstall') ?? '0';
$mainPATH = OEGlobalsBag::getInstance()->getProjectDir() . "/contrib/" . strtolower((string) $db);

$files_array = scandir($mainPATH);
array_shift($files_array); // get rid of "."
array_shift($files_array); // get rid of ".."

foreach ($files_array as $file) {
    $this_file = $mainPATH . "/" . $file;
    if (!str_contains($file, ".zip")) {
        continue;
    }

    if (is_file($this_file)) {
        handle_zip_file($db, $this_file);
    }
}

// load the database
if ($db === 'RXNORM') {
    if (!rxnorm_import(IS_WINDOWS)) {
        echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
        temp_dir_cleanup($db);
        exit;
    }
} elseif ($db === 'SNOMED') {
    if ($rf === "rf2") {
        if (!snomedRF2_import()) {
            echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
            temp_dir_cleanup($db);
            exit;
        }

        drop_old_sct();
        chg_ct_external_torf2();
    } elseif ($version === "US Extension") {
        if (!snomed_import(true)) {
            echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
            temp_dir_cleanup($db);
            exit;
        }

        drop_old_sct2();
        chg_ct_external_torf1();
    } else {
        if (!snomed_import(false)) {
            echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
            temp_dir_cleanup($db);
            exit;
        }

        drop_old_sct2();
        chg_ct_external_torf1();
    }
} elseif ($db === 'CQM_VALUESET') {
    if (!valueset_import($db)) {
        echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
        temp_dir_cleanup($db);
        exit;
    }
} else { // $db == 'ICD'
    if (!icd_import($db)) {
        echo htmlspecialchars(xl('ERROR: Unable to load the file into the database.'), ENT_NOQUOTES) . "<br />";
        temp_dir_cleanup($db);
        exit;
    }
}

// set the revision version in the database
if (!update_tracker_table($db, $file_revision_date, $version, $file_checksum)) {
    echo htmlspecialchars(xl('ERROR: Unable to set the version number.'), ENT_NOQUOTES) . "<br />";
    temp_dir_cleanup($db);
    exit;
}

// done, so clean up the temp directory
if ($newInstall === "1") {
    ?>
    <div><?php echo xlt("Successfully installed the following database") . ": " . text($db); ?></div>
    <?php
} else {
    ?>
    <div><?php echo xlt("Successfully upgraded the following database") . ": " . text($db); ?></div>
    <?php
}

temp_dir_cleanup($db);
?>
