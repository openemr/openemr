<?php

/**
 * Instructions for loading SNOMED Database
 *
 * @package   OpenEMR
 * @author    (Mac) Kevin McAloon <mcaloon@patienthealthcareanalytics.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2012 Patient Healthcare Analytics, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../interface/globals.php");

use OpenEMR\Core\Header;

?>
<?php Header::setupHeader(); ?>

<div class="container">
    <p>
        <?php echo xlt("Steps to install the Snomed database"); ?>:
        <ol>
            <li><?php echo xlt("The first step is to download the SNOMED CT release. Access to SNOMED CT is provided by IHTSDO and their member countries. For more information see") .
            " <a href='https://www.snomed.org/snomed-ct/get-snomed' target='_blank' rel='noopener'>https://www.snomed.org/snomed-ct/get-snomed</a>."; ?>
            </li>
            <li><?php echo xlt("Place the downloaded Snomed database zip file into the following directory"); ?>: contrib/snomed
            </li>
            <li><?php echo xlt("Return to this page and you will be able to complete the Snomed installation process by clicking on the SNOMED section header"); ?>
            </li>
        </ol>
        <h5 class="text-danger"><?php echo xlt("NOTE: Only the Biannual International Snomed Releases and the US Snomed Releases are currently supported"); ?></h5>
        <h5 class="text-danger"><?php echo xlt("The following International Snomed Release languages are supported"); ?>: <?php echo xlt("English"); ?>, <?php echo xlt("Spanish"); ?></h5>
    </p>
</div>
