<?php

/**
 * diagnosis_full.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$encounter = $session->get('encounter', 0);
$pid = $session->get('pid', 0);
$userauthorized = $session->get('userauthorized', 0);

use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Core\Header;
use Symfony\Component\HttpFoundation\Response;

if (
    !AclMain::aclCheckCore('encounters', 'coding_a')
    && !AclMain::aclCheckCore('encounters', 'coding')
) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for encounters/coding: Billing", xl("Billing"));
}

$mode = $_GET['mode'] ?? null;
$id   = $_GET['id'] ?? null;
$type = $_GET['type'] ?? '';
$code = $_GET['code'] ?? '';
$text = $_GET['text'] ?? '';
$tback = '';

if (isset($mode)) {
    CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);
    if (
        !AclMain::aclCheckCore('encounters', 'coding_a', '', 'write')
        && !AclMain::aclCheckCore('encounters', 'coding', '', 'write')
    ) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for encounters/coding write: Billing", xl("Billing"));
    }

    // Every write is confined to the session's patient and encounter.
    // Accept only whole-number ids; anything else becomes 0 and is rejected below.
    $toId = static fn (mixed $value): int => match (true) {
        is_int($value) => $value,
        is_string($value) && ctype_digit($value) => (int) $value,
        default => 0,
    };
    $activePid = $toId($session->get('pid'));
    $activeEncounter = $toId($session->get('encounter'));
    if ($activePid <= 0 || $activeEncounter <= 0) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('No active encounter'));
    }

    // encounters/coding without coding_a allows edits only on the user's own encounters.
    if (
        !AclMain::aclCheckCore('encounters', 'coding_a', '', 'write')
        && BillingUtilities::getEncounterCreator($activePid, $activeEncounter) !== $session->get('authUser')
    ) {
        AccessDeniedHelper::denyWithTemplate('ACL check failed for encounters/coding on an encounter the user did not create: Billing', xl('Billing'));
    }

    $billingId = $toId($id);
    if ($mode == "add") {
        BillingUtilities::addBilling($encounter, $type, $code, $text, $pid, $userauthorized, $session->get('authUserID'));
    } elseif ($mode == "delete") {
        BillingUtilities::deleteBillingInEncounter($billingId, $activePid, $activeEncounter);
    } elseif ($mode == "clear") {
        BillingUtilities::clearBillingInEncounter($billingId, $activePid, $activeEncounter);
    }
}
?>
<html>
<head>
<?php Header::setupHeader(); ?>
</head>

<body class="body_top">

<a href="encounter_bottom.php" onclick="top.restoreSession()">

<span class='title'><?php echo xlt('Billing'); ?></span>
<span class='more'><?php echo text($tback); ?></span></a>

<table class='table-borderless' cellpadding='3' cellspacing='0'>

<?php
if ($result = BillingUtilities::getBillingByEncounter($pid, $encounter, "*")) {
    $billing_html = [];
    $counter = 0;
    foreach ($result as $iter) {
        if ($iter["code_type"] == "ICD9") {
            $html = "<tr>";
            $html .= "<td class='align-middle'></td>" .
                "<td><div><a class='small' href='diagnosis_full.php' onclick='top.restoreSession()'><b>" .
                text($iter["code"]) . "</b> " . text(ucwords(strtolower((string) $iter["code_text"]))) .
                "</a></div></td>\n";
            $billing_html[$iter["code_type"]] .= $html;
            $counter++;
        } elseif ($iter["code_type"] == "COPAY") {
            $billing_html[$iter["code_type"]] .= "<tr><td></td>" .
                "<td><a class='small' href='diagnosis_full.php' onclick='top.restoreSession()'><b>" .
                text($iter["code"]) . "</b> " . text(ucwords(strtolower((string) $iter["code_text"]))) .
                "</a></td>\n";
        } else {
            $billing_html[$iter["code_type"]] .= "<tr><td></td>" .
                "<td><a class='small' href='diagnosis_full.php' onclick='top.restoreSession()'><b>" .
                text($iter["code"]) . "</b> " . text(ucwords(strtolower((string) $iter["code_text"]))) .
                "</a><span class=\"small\">";
            $js = explode(":", (string) $iter['justify']);
            $counter = 0;
            foreach ($js as $j) {
                if (!empty($j)) {
                    if ($counter == 0) {
                        $billing_html[$iter["code_type"]] .= " (<b>" . text($j) . "</b>)";
                    } else {
                        $billing_html[$iter["code_type"]] .= " (" . text($j) . ")";
                    }

                    $counter++;
                }
            }

            $billing_html[$iter["code_type"]] .= "</span></td>";
            $billing_html[$iter["code_type"]] .= "<td>" .
                "<a class=\"link_submit\" href='diagnosis_full.php?mode=clear&id=" .
                attr_url($iter["id"]) . "&csrf_token_form=" . CsrfUtils::collectCsrfToken(session: $session) . "' class='link' onclick='top.restoreSession()'>[" . xlt('Clear Justification') .
                "]</a></td>";
        }

        $billing_html[$iter["code_type"]] .= "<td>" .
            "<a class=\"link_submit\" href='diagnosis_full.php?mode=delete&id=" .
            attr_url($iter["id"]) . "&csrf_token_form=" . CsrfUtils::collectCsrfToken(session: $session) . "' class='link' onclick='top.restoreSession()'>[Delete]</a></td>";
        $billing_html[$iter["code_type"]] .= "</tr>\n";
    }

    foreach ($billing_html as $key => $val) {
        print "<tr><td>" . text($key) . "</td><td><table>" . $val . "</table><td></tr><tr><td height=\"5\"></td></tr>\n";
    }
}

?>
</table>

</body>
</html>
