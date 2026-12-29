<?php

/**
 * lang_constant.php script
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\LanguageService;

// Ensure this script is not called separately
if (!isset($langModuleFlag) || $langModuleFlag !== true) {
    die(function_exists('xlt') ? xlt('Authentication Error') : 'Authentication Error');
}

// gacl control
$thisauth = AclMain::aclCheckCore('admin', 'language');
if (!$thisauth) {
    echo "<html>\n<body>\n";
    echo "<p>" . xlt('You are not authorized for this.') . "</p>\n";
    echo "</body>\n</html>\n";
    exit();
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!empty($_POST['add'])) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    // validate
    if ($_POST['constant_name'] == "") {
            echo xlt('Constant name is blank') . '<br />';
            $err = 'y';
    }

    $sql = "SELECT * FROM lang_constants WHERE constant_name=? limit 1" ;
    $res = QueryUtils::querySingleRow($sql, [$_POST['constant_name']]);
    if ($res) {
        echo xlt('Data Alike is already in database, please change constant name') . '<br />';
        $err = 'y';
    }

    if (!empty($err) && ($err == 'y')) {
        $val_constant = $_POST['constant_name'];
    } else {
            // insert into the main table
        $sql = "INSERT INTO lang_constants SET constant_name=?";
        sqlStatement($sql, [$_POST['constant_name']]);

                // insert into the log table - to allow persistent customizations
        $log_constant = $_POST['constant_name'];
        if (is_string($log_constant)) {
            LanguageService::insertLanguageLog('', '', $log_constant, '');
        }

        echo xlt('Constant') . ' ' . text($_POST['constant_name']) . ' ' . xlt('added') . '<br />';
    }
}

?>

<form name="cons_form" method="post" action="<?php echo attr('?' . QueryString::build(['m' => 'constant', 'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)])); ?>" onsubmit="return top.restoreSession()">
    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
    <!-- Constant Name -->
    <div class="form-group">
        <label for="constantName"><?php  echo xlt('Constant Name'); ?>:</label>
        <input type="text" class="form-control" id="constantName" name="constant_name" size="100" value="<?php echo attr($val_constant ?? ''); ?>">
    </div>
    <!-- Submit Button -->
    <div class="form-group">
        <input type="submit" class="btn btn-primary" name="add" value="<?php echo xla('Add'); ?>">
    </div>
</form>

<span class="text"><?php echo xlt('Please Note: constants are case sensitive and any string is allowed.'); ?></span>

<?php echo activate_lang_tab('constant-link'); ?>
