<?php

/**
 * login_screen.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$ignoreAuth = true;
// Set $sessionAllowWrite to true to prevent session concurrency issues during authorization related code.
// This lands on a brand new session, so globals.php establishes site_id here.
$sessionAllowWrite = true;
require_once("./globals.php");
$session = SessionWrapperFactory::getInstance()->getCoreSession();
$loginUrl = OEGlobalsBag::getInstance()->getString('rootdir') . '/login/login.php?'
    . QueryString::buildUntyped(['site' => $session->get('site_id')]);
?>
<html>
<body>

<script>
 top.location.href = <?php echo js_escape($loginUrl); ?>;
</script>

<a href='<?php echo attr($loginUrl); ?>'><?php echo xlt('Follow manually'); ?></a>

<p>
<?php echo xlt('OpenEMR requires Javascript to perform user authentication.'); ?>

</body>
</html>
