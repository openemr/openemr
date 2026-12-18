<?php

/**
 * old api for 3rd parties
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2021 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

function formHeader($title = "My Form"): void
{
    ?>
    <html>
    <head>
    <?php Header::setupHeader(); ?>
    <title><?php echo text($title); ?></title>
    </head>
    <body background="<?php echo OEGlobalsBag::getInstance()->get('backpic')?>" topmargin=0 rightmargin=0 leftmargin=2 bottommargin=0 marginwidth=2 marginheight=0>
    <?php
}

function formFooter(): void
{
    ?>
    </body>
    </html>
    <?php
}

function formSubmit($tableName, $values, $id, $authorized = "0")
{
    global $attendant_type;

    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    $sqlBindingArray = [$session->get('pid'), $session->get('authProvider'), $session->get('authUser'), $authorized];
    $sql = "insert into " . escape_table_name($tableName) . " set " .  escape_sql_column_name($attendant_type, [$tableName]) . "=?, groupname=?, user=?, authorized=?, activity=1, date = NOW(),";
    foreach ($values as $key => $value) {
        if ($key == "csrf_token_form") {
            continue;
        }
        if (str_starts_with((string) $key, "openemr_net_cpt")) {
            // code to auto add cpt code
            if (!empty($value)) {
                $code_array = explode(" ", (string) $value, 2);

                BillingUtilities::addBilling(date("Ymd"), 'CPT4', $code_array[0], $code_array[1], $session->get('pid'), $authorized, $session->get('authUserID'));
            }
        } elseif ((bool) preg_match("/diagnosis\d$/", (string) $key)) {
            // case where key looks like "[a-zA-Z]*diagnosis[0-9]" which is special, it is used to auto add ICD codes
            // icd auto add ICD9-CM
            if (!empty($value)) {
                $code_array = explode(" ", (string) $value, 2);
                BillingUtilities::addBilling(date("Ymd"), 'ICD9-M', $code_array[0], $code_array[1], $session->get('pid'), $authorized, $session->get('authUserID'));
            }
        } else {
            $sql .= " " . escape_sql_column_name($key, [$tableName]) . " = ?,";
            $sqlBindingArray[] = $value;
        }
    }

    $sql = substr($sql, 0, -1);
    return sqlInsert($sql, $sqlBindingArray);
}


/**
 * @param ?int $pid The form row's patient; null for the session patient. A caller passes one
 *                  only after verifying the form belongs to it (a staff portal-document audit);
 *                  a pid key in $values is then ignored.
 */
function formUpdate($tableName, $values, $id, $authorized = "0", ?int $pid = null)
{
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $sqlBindingArray = [$pid ?? $session->get('pid'), $session->get('authProvider'), $session->get('authUser'), $authorized];
    $sql = "update " . escape_table_name($tableName) . " set pid =?, groupname=?, user=? ,authorized=?, activity=1, date = NOW(),";
    foreach ($values as $key => $value) {
        if ($key == "csrf_token_form") {
            continue;
        }
        // A verified $pid is final; a pid in the submitted values must not assign over it.
        if ($pid !== null && $key === 'pid') {
            continue;
        }
        $sql .= " " . escape_sql_column_name($key, [$tableName]) . " = ?,";
        $sqlBindingArray[] = $value;
    }

    $sql = substr($sql, 0, -1);
    $sql .= " where id=?";
    $sqlBindingArray[] = $id;

    return sqlInsert($sql, $sqlBindingArray);
}

function formJump($address = ''): void
{
    echo "<script>\n";
    if ($address) {
        echo "top.restoreSession();\n";
        echo "location.href = " . js_escape($address) . ";\n";
    } else {
        echo "parent.closeTab(window.name, true);\n";
    }
    echo "</script>\n";
    // TBD: Exit seems wrong here, but that's how it has been forever.
    exit;
}

function formFetch($tableName, $id, $cols = "*", $activity = "1")
{
        // Run through escape_table_name() function to support dynamic form names in addition to mitigate sql table casing issues.
    return sqlQuery("select " . escape_sql_column_name(process_cols_escape($cols), [$tableName]) . " from " . escape_table_name($tableName) . " where id=? and pid = ? and activity like ? order by date DESC LIMIT 0,1", [$id,OEGlobalsBag::getInstance()->get('pid'),$activity]) ;
}

function formDisappear($tableName, $id): bool
{
        // Run through escape_table_name() function to support dynamic form names in addition to mitigate sql table casing issues.
    if (sqlStatement("update " . escape_table_name($tableName) . " set activity = '0' where id=? and pid=?", [$id, $pid])) {
        return true;
    }

    return false;
}

function formReappear($tableName, $id): bool
{
        // Run through escape_table_name() function to support dynamic form names in addition to mitigate sql table casing issues.
    if (sqlStatement("update " . escape_table_name($tableName) . " set activity = '1' where id=? and pid=?", [$id, $pid])) {
        return true;
    }

    return false;
}
