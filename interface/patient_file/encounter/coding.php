<?php

/**
 * TODO: @adunsulag need to find out if this file is used anywhere anymore since it links out to prescriptions and will be impacted by encounter navigation changes.
 * coding.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);

use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$code_types = CodeTypeRegistry::codeTypes();

?>
<html>
<head>
<?php Header::setupHeader(); ?>

<!-- DBC STUFF ================ -->

</head>
<body class="body_bottom">

<dl>
<dt><span href="coding.php" class="title"><?php echo xlt('Coding'); ?></span></dt>

<dd><a class="text" href="superbill_codes.php"
 target="_parent"
 onclick="top.restoreSession()">
<?php echo xlt('Superbill'); ?></a></dd>

<?php foreach ($code_types as $key => $value) { ?>
<dd><a class="text" href="<?php echo attr('search_code.php?' . QueryString::build(['type' => $key])); ?>"
 target="Codes" onclick="top.restoreSession()">
    <?php echo text($key); ?> <?php echo xlt('Search'); ?></a></dd>
<?php } ?>

<dd><a class="text" href="copay.php" target="Codes" onclick="top.restoreSession()"><?php echo xlt('Copay'); ?></a></dd>
<dd><a class="text" href="other.php" target="Codes" onclick="top.restoreSession()"><?php echo xlt('Other'); ?></a></dd><br />

<?php if (!OEGlobalsBag::getInstance()->getBoolean('disable_prescriptions')) { ?>
<dt><span href="coding.php" class="title"><?php echo xlt('Prescriptions'); ?></span></dt>
<dd><a class="text" href="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/controller.php?' . QueryString::buildUntyped(['controller' => 'prescription', 'action' => 'list', 'id' => $pid])); ?>"
 target="Codes" onclick="top.restoreSession()"><?php echo xlt('List Prescriptions'); ?></a></dd>
<dd><a class="text" href="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/controller.php?' . QueryString::buildUntyped(['controller' => 'prescription', 'action' => 'edit', 'id' => '', 'pid' => $pid])); ?>"
 target="Codes" onclick="top.restoreSession()"><?php echo xlt('Add Prescription'); ?></a></dd>
<?php }; // if (!$GLOBALS['disable_prescriptions']) ?>
</dl>

</body>
</html>
