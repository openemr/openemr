<?php

/**
 * Instructions for loading ICD10 Database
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
        <?php echo xlt("Steps to install the ICD 10 database"); ?>:
        <ol>
            <li><?php echo xlt("The raw data feed release can be obtained from"); ?> <a class='font-weight-bold' href="https://www.cms.gov/Medicare/Coding/ICD10/index" target="_blank" rel="noopener"><?php echo xlt("this location"); ?></a>
            </li>
            <li><?php echo xlt("Place the downloaded ICD 10 database zip files into the following directory"); ?>: contrib/icd10
            </li>
            <li><?php echo xlt("Return to this page and you will be able to complete the ICD10 installation process by clicking on the ICD10 section header"); ?>
            </li>
        </ol>
    </p>
</div>
