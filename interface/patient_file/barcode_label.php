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

use OpenEMR\Common\Barcode\BarcodeLabelPdf;
use OpenEMR\Common\Barcode\BarcodeType;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PatientService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

require_once("../globals.php");

$code = (new PatientService())->getPubpid(PatientSessionUtil::getPid()) ?? '';
$type = BarcodeType::fromBarcodeLabelType(OEGlobalsBag::getInstance()->getString('barcode_label_type'));

if (!$type instanceof BarcodeType || $code === '' || !$type->canEncode($code)) {
    (new Response(
        xl('This patient ID cannot be printed as the configured barcode type.'),
        Response::HTTP_UNPROCESSABLE_ENTITY,
        ['Content-Type' => 'text/plain; charset=utf-8'],
    ))->send();
    exit;
}

(new Response(BarcodeLabelPdf::build($type, $code), Response::HTTP_OK, [
    'Content-Type' => 'application/pdf',
    'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'barcode_label.pdf'),
    'Cache-Control' => 'private, max-age=0, must-revalidate',
]))->send();
