<?php

/**
 * Instructions for loading RXNORM Database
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
        <?php echo xlt("Steps to install the RxNorm database"); ?>:
        <ol>
            <li><?php echo xlt("The first step is to open an account with the Unified Medical Language System web site"); ?> <a class='font-weight-bold' href="https://utslogin.nlm.nih.gov/cas/login" target="_blank" rel="noopener"><?php echo xlt("here"); ?></a>
            </li>
            <li><?php echo xlt("Then the raw data feed release can be obtained from"); ?> <a class='font-weight-bold' href="https://www.nlm.nih.gov/research/umls/rxnorm/docs/rxnormfiles.html" target="_blank" rel="noopener"><?php echo xlt("this location"); ?></a>
            </li>
            <li><?php echo xlt("Place the downloaded RxNorm database zip file into the following directory"); ?>: contrib/rxnorm.
            </li>
            <li><?php echo xlt("Return to this page and you will be able to complete the RxNorm installation process by clicking on the RXNORM section header"); ?>
            </li>
        </ol>
        <h5 class="text-danger"><?php echo xlt("NOTE: Only the full monthly RxNorm release is currently supported"); ?></h5>
        <h5 class="text-danger"><?php echo xlt("NOTE: The import can take up to several hours"); ?></h5>
    </p>
</div>
