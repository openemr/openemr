<?php

/**
 * interface/patient_file/barcode_label.php Displaying a PDF file of Labels for printing.
 *
 * Program for displaying Barcode Label
 * via the popups on the left nav screen
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Terry Hill <terry@lillysystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2014 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Barcode\BarcodeType;
use OpenEMR\Common\Barcode\FpdfBarcodeRenderer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

require_once("../globals.php");

$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);
$pubpid = QueryUtils::fetchSingleValue('SELECT pubpid FROM patient_data WHERE pid = ? LIMIT 1', 'pubpid', [$pid]);
$code = is_string($pubpid) ? $pubpid : '';
$type = BarcodeType::fromBarcodeLabelType(OEGlobalsBag::getInstance()->getString('barcode_label_type'));

if (!$type instanceof BarcodeType || $code === '' || !$type->canEncode($code)) {
    (new Response(
        xl('This patient ID cannot be printed as the configured barcode type.'),
        Response::HTTP_UNPROCESSABLE_ENTITY,
        ['Content-Type' => 'text/plain; charset=utf-8'],
    ))->send();
    exit;
}

// The label is a 102 x 252 mm portrait page that reads bottom to top. Draw it
// upright on a landscape page and let the PDF viewer turn it a quarter turn.
$pageWidth = 252;
$margin = 6;
$barcodeCenterX = $pageWidth / 2;
$barcodeTop = 10;
// The tallest barcode that leaves room for the text under it
$maxBarcodeHeight = 54;
$textGap = 33;
$fontSize = 28;

$barcode = $type->encode($code);
$widthFit = ($pageWidth - 2 * $margin) / $barcode->width;
if ($type->isTwoDimensional()) {
    // Four-millimeter square modules, smaller when the symbol would not fit
    $moduleWidth = min(4.0, $widthFit, $maxBarcodeHeight / $barcode->height);
    $rowHeight = $moduleWidth;
} else {
    // One millimeter per module, narrower when that would run off the page
    $moduleWidth = min(1.0, $widthFit);
    $rowHeight = 40 / $barcode->height;
}
$barcodeWidth = $barcode->width * $moduleWidth;
$barcodeHeight = $barcode->height * $rowHeight;

$pdf = new FPDF('L', 'mm', [102, $pageWidth]);
$pdf->AddPage('L', [102, $pageWidth], 270);
(new FpdfBarcodeRenderer($moduleWidth, $rowHeight))->draw($pdf, $barcode, $barcodeCenterX - $barcodeWidth / 2, $barcodeTop);

$text = $type->humanReadable($code);
$pdf->SetFont('Arial', 'B', $fontSize);
$pdf->SetTextColor(0, 0, 0);
$pdf->Text($barcodeCenterX - $pdf->GetStringWidth($text) / 2, $barcodeTop + $barcodeHeight + $textGap, $text);

$document = $pdf->Output('S');
if (!is_string($document)) {
    throw new \UnexpectedValueException('FPDF returned no document');
}
(new Response($document, Response::HTTP_OK, [
    'Content-Type' => 'application/pdf',
    'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'barcode_label.pdf'),
    'Cache-Control' => 'private, max-age=0, must-revalidate',
]))->send();
