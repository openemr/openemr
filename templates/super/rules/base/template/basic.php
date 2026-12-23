<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
?>
<!DOCTYPE html>
<html>
<head>
    <!-- TODO: FIX No Bootstrap header !-->
    <?php Header::setupHeader(['opener']); ?>

    <?php if ($session->get('language_direction') === "rtl") { ?>
        <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->get('themes_static_relative'); ?>/misc/rtl_rules.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
    <?php } else { ?>
        <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->get('themes_static_relative'); ?>/misc/rules.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
    <?php } ?>
</head>

<body class='body_top'>
    <div class="<?php echo isset($viewBean->_view_body_fluid) ? "container-fluid" : "container-xl" ?>">
        <?php
        if (file_exists($viewBean->_view_body)) {
            require_once($viewBean->_view_body);
        }
        ?>
    </div>
</body>
</html>
