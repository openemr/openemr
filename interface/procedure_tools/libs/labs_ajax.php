<?php

/**
 * labs_ajax.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../../interface/globals.php");

use Mpdf\Mpdf;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Services\Storage\CacheDirectory;
use Symfony\Component\HttpFoundation\Response;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med: Labs Ajax", xl("Labs"));
}

function orderDate($order)
{
    $sql = "SELECT DATE_FORMAT(date_ordered, '%m/%d/%Y') AS date_ordered FROM procedure_order WHERE procedure_order_id = ? ";
    return sqlQuery($sql, [$order]);
}

$action = InputString::of(CurrentRequest::get()->query, 'action');

if ($action === 'code_detail') {
    $code = strtoupper((string) InputString::of(CurrentRequest::get()->query, 'code'));
    $dos = [];

    $query = "SELECT detail.name, ord.procedure_code AS code, detail.name AS title, detail.description, detail.notes FROM procedure_type det ";
    $query .= "LEFT JOIN procedure_type ord ON ord.procedure_type_id = detail.parent ";
    $query .= "WHERE ord.activity = 1 AND detail.procedure_type = 'det' AND ord.procedure_code  = ? ";
    $query .= "ORDER BY detail.seq ";
    $result = sqlStatement($query, [$code]);
    echo "<html><head>";
    Header::setupHeader();
    echo "</head><body style='overflow-x: hidden;'>";
    echo "<div class='row'>\n";
    echo "<div class='col-10 col-sm-offset-1'><h4>" . xlt('Test Code Information') . "</h4>\n";
    $none = true;
    while ($data = sqlFetchArray($result)) {
        if (empty($data['notes'])) {
            continue;
        }
        $none = false;
        echo "<div><b><h5 style='margin-bottom:0'>" . text($data['name']) . "</h5></b>\n";
        echo "<span class='col-12'>" . nl2br(text($data['notes'])) . "</span>\n";
        echo "</div>\n";
    }
    if ($none) {
        echo "<h4 style='margin-bottom:0'>" . xlt("Details Not Available") . "</h4>\n";
        echo "<div class='pr-5'>\n";
        echo xlt("Contact your Lab representative.") . "\n";
        echo xlt("Additional information may be available");
        echo "</div>\n";
    }
    echo "</div></div></body></html>";
}

if ($action === 'print_labels') {
    $query = CurrentRequest::get()->query;
    $client = InputString::of(CurrentRequest::get()->query, 'acctid');
    $pid = $query->getInt('pid');
    if ($pid <= 0) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, 'Missing PID.');
    }
    $order = InputString::of(CurrentRequest::get()->query, 'order');
    $specimen = [];
    // createLabels() in interface/forms/procedure_order/common.php appends a
    // trailing `;` after each specimen, so strip it before splitting to avoid
    // an empty tail element inflating the bound-check count.
    $specimens = explode(";", rtrim((string) InputString::of(CurrentRequest::get()->query, 'specimen'), ";"));
    $patient = strtoupper((string) InputString::of(CurrentRequest::get()->query, 'patient'));
    $order_date = orderDate($order);
    $dob = InputString::of(CurrentRequest::get()->query, 'dob');
    $count = $query->getInt('count') ?: 1;

    $maxCount = 50;
    $maxSpecimens = 50;
    $maxTotalLabels = 500;
    $specimenCount = count($specimens);
    if (
        $count > $maxCount
        || $specimenCount > $maxSpecimens
        || ($count * $specimenCount) > $maxTotalLabels
    ) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, 'Label print bounds exceeded.');
    }

    $pdf = new mPDF([
        'tempDir' => (new CacheDirectory())->for('openemr-mpdf'),
        'mode' => 'utf-8',
        'format' => [45, 19],
        'default_font_size' => '9',
        'default_font' => 'courier',
        'margin_left' => '0',
        'margin_right' => '0',
        'margin_top' => '1mm',
        'margin_bottom' => '0',
        'margin_header' => '0',
        'margin_footer' => '0'
    ]);
    $pdf->text_input_as_HTML = true;

    while ($count > 0) {
        foreach ($specimens as $t) {
            if (empty($t)) {
                continue;
            }
            $ord = $t === 'none' ? $order : $order . '-' . $t;

            $pdf->AddPage();
            $barcode = '<div style="text-align: center;vertical-align: bottom;">';
            $pdf->SetFont('', 'B', 8);
            $pdf->writeCell(0, 3, $patient, 0, 1, 'C');
            $pdf->SetFont('', '', 7);
            $pdf->writeCell(0, 3, 'CLIENT#: ' . $client . '-WDL', 0, 1, 'C');
            $pdf->writeCell(0, 3, 'DOS: ' . $order_date['date_ordered'], 0, 1, 'C');
            $pdf->writeCell(0, 3, 'DOB: ' . $dob, 0, 1, 'C');
            $code_info = $client . '-' . $ord;
            $barcode .= '<barcode size=".6" pr=".4" code="' . attr($code_info) . '" type="C39" /></div>';
            $pdf->writeHTML($barcode);
        }
        $count--;
    }

    $label_file = $patient . "-" . $client . "_" . $order . "_LABEL.pdf";
    // send to display where user decides to print etc...
    try {
        $pdf->Output($label_file, 'I');
    } catch (\Throwable $e) {
        echo $e->getMessage();
    }
}
