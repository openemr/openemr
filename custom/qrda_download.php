<?php

/**
 * QRDA Download
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// This program exports(Download) to QRDA Category III XML.

require_once("../interface/globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

if (!AclMain::aclCheckCore('patients', 'med')) {
    http_response_code(403);
    exit;
}

$qrda_fname = InputString::of(CurrentRequest::get()->query, 'qrda_fname');
check_file_dir_name($qrda_fname);

if ($qrda_fname != "") {
    $qrda_file_path = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/cqm_qrda/";
    $xmlurl = $qrda_file_path . $qrda_fname;

    header("Pragma: public"); // required
    header("Expires: 0");
    header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
    header("Cache-Control: private", false); // required for certain browsers
    header('Content-type: application/xml');
    header('Content-Disposition: attachment; filename="' . basename($xmlurl) . '";');
    header("Content-Transfer-Encoding: binary");
    header("Content-Length: " . filesize($xmlurl));
    ob_clean();
    flush();
    readfile($xmlurl);
} else {
    echo xlt("File path not found.");
}
