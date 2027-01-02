<?php

/**
 * forms/eye_mag/SpectacleRx.php
 *
 * Functions for printing a glasses prescription
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ray Magauran <magauran@MedFetch.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016 Raymond Magauran <magauran@MedFetch.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use Composer\Pcre\Preg;
use Mpdf\Mpdf;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Forms\EyeMag\EyeFormData;
use OpenEMR\Forms\EyeMag\ProviderSignature;
use OpenEMR\Forms\EyeMag\RefType;
use OpenEMR\Forms\EyeMag\RxType;
use OpenEMR\Pdf\ConfigMpdf;
use OpenEMR\Services\FacilityService;
use Symfony\Component\HttpFoundation\Response;
use function OpenEMR\Forms\EyeMag\Clinical\eye_mag_column_exists;

$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcdir . "/options.inc.php");
require_once($srcdir . "/report.inc.php");
require_once($srcdir . "/patient.inc.php");
require_once($srcdir . "/forms.inc.php");
require_once(__DIR__ . "/php/clinical_helpers.php");

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$authUserId = EyeFormData::integer($session->get('authUserID') ?? 0);
$canEditLogo = AclMain::aclCheckCore('admin', 'super');
$facilityService = new FacilityService();

if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med: SpectacleRx", xl("Spectacle Rx"));
}

$form_name = "Eye Form";
$form_folder = "eye_mag";
require_once("php/" . $form_folder . "_functions.php");


$RX_expir = "+1 years";
$CTL_expir = "+6 months";
/** Prefer the combined prism description, falling back to legacy horizontal and vertical components. */
$dispensePrismText = static function ($combined, $horizontalPower, $horizontalBase, $verticalPower, $verticalBase): string {
    $combined = trim(EyeFormData::text($combined));
    if ($combined !== '') {
        return $combined;
    }

    $parts = [];
    $horizontalPower = trim(EyeFormData::text($horizontalPower));
    $verticalPower = trim(EyeFormData::text($verticalPower));
    if ($horizontalPower !== '') {
        $parts[] = trim($horizontalPower . ' ' . trim(EyeFormData::text($horizontalBase)));
    }
    if ($verticalPower !== '') {
        $parts[] = trim($verticalPower . ' ' . trim(EyeFormData::text($verticalBase)));
    }
    return implode(' ', $parts);
};

// pid comes from the session (patient context), not the request. For
// save_pdf/print_view POST/GET flows the session patient context may not be
// refreshed yet, so allow the explicit request pid for those read-only
// print/save paths. Mutations (mode=update, dispensed, RXTYPE) still require
// the session pid.
$isPdfOrPrintRequest = (
    (string) (CurrentRequest::get()->request->get('save_pdf', CurrentRequest::get()->query->get('save_pdf')) ?? '') === '1'
    || (string) (CurrentRequest::get()->request->get('print_view', CurrentRequest::get()->query->get('print_view')) ?? '') === '1'
);
// Never let a request-supplied pid reach a write path: the dispense
// update/remove, RXTYPE autosave and the dispensed-history page are all
// scoped to the session patient. A print/save flag on the same request must
// not relax that scoping.
$requestMode = (string) (CurrentRequest::get()->request->get('mode', CurrentRequest::get()->query->get('mode')) ?? '');
$isMutationRequest = in_array($requestMode, ['update', 'remove'], true)
    || CurrentRequest::get()->request->has('dispensed')
    || CurrentRequest::get()->query->has('dispensed');
$pid = PatientSessionUtil::getPid();
if ($pid <= 0 && $isPdfOrPrintRequest && !$isMutationRequest) {
    // Read-only print/save path: fall back to the explicit request pid so the
    // PDF can be generated and the print view rendered even when the session
    // patient context hasn't been refreshed.
    $pid = EyeFormData::integer(CurrentRequest::get()->request->get('pid', CurrentRequest::get()->query->get('pid')) ?? 0);
}
if ($pid <= 0) {
    (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('Missing PID.'));
}
$form_id = CurrentRequest::get()->request->get('form_id', CurrentRequest::get()->query->get('form_id')) ?? null;

$query = "select  *,form_encounter.date as encounter_date
               from forms,form_encounter,form_eye_base,
                form_eye_hpi,form_eye_ros,form_eye_vitals,
                form_eye_acuity,form_eye_refraction,form_eye_biometrics,
                form_eye_external, form_eye_antseg,form_eye_postseg,
                form_eye_neuro,form_eye_locking
                    where
                    forms.deleted != '1'  and
                    forms.formdir='eye_mag' and
                    forms.encounter=form_encounter.encounter  and
                    forms.form_id=form_eye_base.id and
                    forms.form_id=form_eye_hpi.id and
                    forms.form_id=form_eye_ros.id and
                    forms.form_id=form_eye_vitals.id and
                    forms.form_id=form_eye_acuity.id and
                    forms.form_id=form_eye_refraction.id and
                    forms.form_id=form_eye_biometrics.id and
                    forms.form_id=form_eye_external.id and
                    forms.form_id=form_eye_antseg.id and
                    forms.form_id=form_eye_postseg.id and
                    forms.form_id=form_eye_neuro.id and
                    forms.form_id=form_eye_locking.id and
                    forms.form_id=? and
                    forms.encounter=? and
                    forms.pid=? ";

    $data = QueryUtils::querySingleRow($query, [$form_id, CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter')) ?? '', $pid]) ?: [];
// Measured monocular PDs are a fallback only: keep a monocular value the
// refraction row already carries instead of overwriting it with the
// (possibly empty) measured column.
if (trim(EyeFormData::text($data['ODMPDD'] ?? '')) === '' && is_numeric($data['ODPDMeasured'] ?? null)) {
    $data['ODMPDD'] = $data['ODPDMeasured'];
}
if (trim(EyeFormData::text($data['OSMPDD'] ?? '')) === '' && is_numeric($data['OSPDMeasured'] ?? null)) {
    $data['OSMPDD'] = $data['OSPDMeasured'];
}
    $data['BPDD']   = trim(EyeFormData::text($data['BPDD'] ?? ''));
if ($data['BPDD'] === '' && is_numeric($data['ODMPDD']) && is_numeric($data['OSMPDD'])) {
    $data['BPDD'] = rtrim(rtrim(number_format(EyeFormData::number($data['ODMPDD']) + EyeFormData::number($data['OSMPDD']), 2, '.', ''), '0'), '.');
}
$pdCandidates = [];
// Binocular PD candidates only: recorded binocular values and matching
// right/left monocular pairs (summed below). A single monocular PD is
// never a binocular distance.
foreach (['BPDD','BPDN','ARBPDD','MRBPDD','CRBPDD','CTLBPDD'] as $pdKey) {
    $v = trim(EyeFormData::text($data[$pdKey] ?? ''));
    if ($v !== '' && is_numeric($v)) {
        $pdCandidates[] = (float)$v;
    }
}
foreach ([['ODMPDD','OSMPDD'],['ODMPDN','OSMPDN'],['ODPDMeasured','OSPDMeasured']] as $pair) {
    $a = trim(EyeFormData::text($data[$pair[0]] ?? ''));
    $b = trim(EyeFormData::text($data[$pair[1]] ?? ''));
    if ($a !== '' && $b !== '' && is_numeric($a) && is_numeric($b)) {
        $pdCandidates[] = (float)$a + (float)$b;
    }
}
$pdCandidates = array_values(array_unique($pdCandidates));
$pdHighestRecorded = count($pdCandidates) > 1;
if ($pdCandidates !== []) {
    $bestPd = max($pdCandidates);
    $data['BPDD'] = rtrim(rtrim(number_format($bestPd, 2, '.', ''), '0'), '.');
}
    @extract($data);

    // Defaults for the form columns extracted from the joined form_eye_*
    // tables above. The query always returns a row for the encounter, but
    // individual columns can be NULL when never populated in the UI; PHPStan
    // can't see through @extract() so declare every read up-front.
    $encounter = CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter')) ?? $session->get('encounter');
    $ODPDMeasured ??= '';
    $OSPDMeasured ??= '';
    $ODMPDD ??= '';
    $OSMPDD ??= '';
    $ODHPD ??= '';
    $ODHBASE ??= '';
    $ODVPD ??= '';
    $ODVBASE ??= '';
    $ODSLABOFF ??= '';
    $ODVERTEXDIST ??= '';
    $OSHPD ??= '';
    $OSHBASE ??= '';
    $OSVPD ??= '';
    $OSVBASE ??= '';
    $OSSLABOFF ??= '';
    $OSVERTEXDIST ??= '';
    $ODMPDN ??= '';
    $OSMPDN ??= '';
    $BPDN ??= '';
    $LENS_MATERIAL ??= '';
    $LENS_TREATMENTS ??= '';
    // Prefill lens material/treatments from the Wear section (same encounter)
    // so the dispense form opens with the patient's current picks, changeable.
    // A value already set above (edit path) always wins over the wear default.
if (
    ($LENS_MATERIAL === '' || $LENS_TREATMENTS === '')
    && eye_mag_column_exists('form_eye_mag_wearing', 'LENS_MATERIAL')
    && eye_mag_column_exists('form_eye_mag_wearing', 'LENS_TREATMENTS')
) {
    $wearLens = QueryUtils::querySingleRow(
        "SELECT LENS_MATERIAL, LENS_TREATMENTS FROM form_eye_mag_wearing WHERE PID=? AND FORM_ID=? AND ENCOUNTER=? ORDER BY RX_NUMBER LIMIT 1",
        [$pid, $form_id ?? null, $encounter ?? null]
    );
    if ((bool) ($wearLens)) {
        if ($LENS_MATERIAL === '' && (bool) ($wearLens['LENS_MATERIAL'] ?? null)) {
            $LENS_MATERIAL = $wearLens['LENS_MATERIAL'];
        }
        if ($LENS_TREATMENTS === '' && (bool) ($wearLens['LENS_TREATMENTS'] ?? null)) {
            $LENS_TREATMENTS = $wearLens['LENS_TREATMENTS'];
        }
    }
}
// POSTed dispense values (including save_pdf print flow) should override defaults.
$postedLensMaterial = CurrentRequest::get()->request->get('LENS_MATERIAL', CurrentRequest::get()->query->get('LENS_MATERIAL'));
$hasPostedLensMaterial = is_string($postedLensMaterial) && $postedLensMaterial !== '';
if ($hasPostedLensMaterial) {
    $LENS_MATERIAL = $postedLensMaterial;
}
$postedTreatPicked = [];
foreach (CurrentRequest::get()->request->all() as $pKey => $pVal) {
    $pKey = EyeFormData::text($pKey);
    if (str_starts_with($pKey, 'LENS_TREATMENTS_') && is_array($pVal)) {
        foreach ($pVal as $one) {
            $one = trim(EyeFormData::text($one));
            if ($one !== '' && !in_array($one, $postedTreatPicked, true)) {
                $postedTreatPicked[] = $one;
            }
        }
    }
}
if ($postedTreatPicked !== []) {
    $LENS_TREATMENTS = implode('|', $postedTreatPicked);
} elseif (CurrentRequest::get()->request->has('LENS_TREATMENTS') || CurrentRequest::get()->request->get('save_pdf')) {
    // Hidden LENS_TREATMENTS is always posted; if no checkboxes selected, clear.
    $postedTreatments = CurrentRequest::get()->request->get('LENS_TREATMENTS', null);
    if (is_string($postedTreatments)) {
        $LENS_TREATMENTS = trim($postedTreatments);
    } elseif ($postedTreatPicked === []) {
        // save_pdf with no selected treatment checkboxes means none selected.
        $hasTreatField = false;
        foreach (array_keys(CurrentRequest::get()->request->all()) as $k) {
            if (str_starts_with(EyeFormData::text($k), 'LENS_TREATMENTS_')) {
                $hasTreatField = true;
                break;
            }
        }
        if ($hasTreatField) {
            $LENS_TREATMENTS = '';
        }
    }
}
$hasPostedLensTreatments = $postedTreatPicked !== [] || CurrentRequest::get()->request->has('LENS_TREATMENTS');
// Pull PD values from Wear Rx rows so non-Wear dispense (MR/CR/AR/CTL etc.)
// can use the highest recorded PD, including Wear-only PDs.
$wearPdRows = QueryUtils::fetchRecords(
    "SELECT BPDD,BPDN,ODMPDD,OSMPDD,ODMPDN,OSMPDN FROM form_eye_mag_wearing WHERE PID=? AND FORM_ID=? AND ENCOUNTER=?",
    [$pid, $form_id ?? null, $encounter ?? null]
);
foreach ($wearPdRows as $wearPdRow) {
    foreach (['BPDD','BPDN'] as $pdKey) {
        $v = trim(EyeFormData::text($wearPdRow[$pdKey] ?? ''));
        if ($v !== '' && is_numeric($v)) {
            $pdCandidates[] = (float)$v;
        }
    }
    foreach ([['ODMPDD','OSMPDD'],['ODMPDN','OSMPDN']] as $pair) {
        $a = trim(EyeFormData::text($wearPdRow[$pair[0]] ?? ''));
        $b = trim(EyeFormData::text($wearPdRow[$pair[1]] ?? ''));
        if ($a !== '' && $b !== '' && is_numeric($a) && is_numeric($b)) {
            $pdCandidates[] = (float)$a + (float)$b;
        }
    }
}
$pdCandidates = array_values(array_unique($pdCandidates));
$pdHighestRecorded = count($pdCandidates) > 1;
if ($pdCandidates !== []) {
    $bestPd = max($pdCandidates);
    $data['BPDD'] = rtrim(rtrim(number_format($bestPd, 2, '.', ''), '0'), '.');
    $BPDD = $data['BPDD'];
}
    $CTL_COMMENTS ??= '';
    $CTLODQUANTITY ??= '';
    $CTLOSQUANTITY ??= '';

if (!isset($refType) || !in_array($refType, [RefType::W, RefType::OR], true)) {
    // Fill a missing monocular PD from the measured column; never erase one
    // that came from the joined refraction row.
    if (trim(EyeFormData::text($ODMPDD)) === '') {
        $ODMPDD = $ODPDMeasured;
    }
    if (trim(EyeFormData::text($OSMPDD)) === '') {
        $OSMPDD = $OSPDMeasured;
    }
}
    $BPDD = trim(EyeFormData::text($data['BPDD']));
if ($BPDD === '' && is_numeric($data['ODMPDD'] ?? null) && is_numeric($data['OSMPDD'] ?? null)) {
    $BPDD = rtrim(rtrim(number_format(EyeFormData::number($data['ODMPDD']) + EyeFormData::number($data['OSMPDD']), 2, '.', ''), '0'), '.');
}

    // Mutation branches below (mode=update/remove, RXTYPE=..., dispensed=1)
    // do not send an encounter, so the querySingleRow above returns [] and
    // these lookups run with missing keys. Fall back to null rather than
    // emit undefined-array-key warnings on every mutation request.
    $query      = "SELECT * FROM users where id = ?";
    $prov_data = EyeFormData::row(QueryUtils::querySingleRow($query, [$data['provider_id'] ?? null]));

    $query      = "SELECT * FROM patient_data where pid=?";
    $pat_data   = QueryUtils::querySingleRow($query, [$data['pid'] ?? null]);

    // For save_pdf requests, populate patient data from the request if the
    // session/form data wasn't loaded (no form data query ran).
if (!$pat_data) {
    $pat_data = QueryUtils::querySingleRow("SELECT * FROM patient_data where pid=?", [$pid]) ?: [];
}
    $encounter = EyeFormData::integer(CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter')) ?? $encounter ?? 0);

    $practice_data = $facilityService->getPrimaryBusinessEntity();

    $visit_date = oeFormatShortDate($data['encounter_date'] ?? null);

$RXTYPE ??= '';
if ((CurrentRequest::get()->request->get('mode', CurrentRequest::get()->query->get('mode')) ?? '') == "update") {
    //store any changed fields in dispense table
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    $table_name = "form_eye_mag_dispense";
    // Confirm the target dispense row belongs to the session patient before
    // handing it to formUpdate(); formUpdate scopes only by id and rewrites
    // the row's pid to the session pid, so a submission with another
    // patient's row id would silently pull that row into the current chart.
    $updateId = CurrentRequest::get()->request->getInt('id');
    if ($updateId <= 0) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, 'Missing dispense row id.');
    }
    $ownerPid = QueryUtils::fetchSingleValue(
        'SELECT pid FROM form_eye_mag_dispense WHERE id = ? AND pid = ?',
        'pid',
        [$updateId, $pid]
    );
    if ($ownerPid === null) {
        AccessDeniedHelper::deny('SpectacleRx dispense update: row does not belong to session pid');
    }
    $query = "show columns from " . $table_name;
    $dispense_fields = QueryUtils::sqlStatementThrowException($query);
    $fields = [];
    if (sqlNumRows($dispense_fields) > 0) {
        while ($row = QueryUtils::fetchArrayFromResultSet($dispense_fields)) {
            // exclude critical columns/fields, define below as needed.
            // The visit (encounter and REFDATE) is set when the prescription is dispensed.
            if (
                in_array($row['Field'], ['id', 'pid', 'user', 'groupname', 'authorized', 'activity', 'date', 'encounter', 'REFDATE'], true)
            ) {
                continue;
            }

            if (isset(CurrentRequest::get()->request->all()[$row['Field']])) {
                $fields[$row['Field']] = CurrentRequest::get()->request->all()[$row['Field']];
            }
        }
        // Lens treatments post as LENS_TREATMENTS_<W>[] (one checkbox group per
        // Rx block), never as the bare column name — so the loop above never
        // sees them. Merge every posted group pipe-joined (the read side
        // explodes on "|") so picks are actually retained.
        $treatPicked = [];
        foreach (CurrentRequest::get()->request->all() as $pKey => $pVal) {
            if (str_starts_with(EyeFormData::text($pKey), 'LENS_TREATMENTS_') && is_array($pVal)) {
                foreach ($pVal as $one) {
                    $one = trim(EyeFormData::text($one));
                    if ($one !== '' && !in_array($one, $treatPicked, true)) {
                        $treatPicked[] = $one;
                    }
                }
            }
        }
        if ((bool) ($treatPicked) && eye_mag_column_exists('form_eye_mag_dispense', 'LENS_TREATMENTS')) {
            $fields['LENS_TREATMENTS'] = implode('|', $treatPicked);
        }
        // The near/mid ADD controls post as ODADD2/ODMIDADD (and OS equivalents)
        // while the dispense columns are ODADD/ODMIDADD: map the near control
        // onto its column so an edit is not silently dropped.
        $postedFields = CurrentRequest::get()->request->all();
        foreach (['OD' => 'ODADD2', 'OS' => 'OSADD2'] as $side => $control) {
            if (isset($postedFields[$control]) && is_scalar($postedFields[$control])) {
                $fields[$side . 'ADD'] = EyeFormData::text($postedFields[$control]);
            }
        }
        // An explicitly cleared combined prism must also clear the legacy
        // horizontal/vertical components, or the display fallback brings the
        // old prism back.
        foreach (['OD', 'OS'] as $side) {
            $postedPrism = CurrentRequest::get()->request->get($side . 'PRISM');
            if (is_string($postedPrism) && trim($postedPrism) === '') {
                $fields[$side . 'HPD'] = '';
                $fields[$side . 'HBASE'] = '';
                $fields[$side . 'VPD'] = '';
                $fields[$side . 'VBASE'] = '';
            }
        }
        // Only overwrite RXTYPE with a real selection; the hidden field is
        // empty on some autosave requests and clobbering the row with '' lost it.
        $postedRxTypeName = CurrentRequest::get()->request->get('RXTYPE');
        $postedRxType = is_string($postedRxTypeName) ? RxType::fromLabel($postedRxTypeName) : null;
        if ($postedRxType !== null) {
            $fields['RXTYPE'] = $postedRxType->name;
        }
        $insert_this_id = formUpdate($table_name, $fields, $updateId, $session->get('userauthorized'));
    }
    exit;
}
if ((CurrentRequest::get()->request->get('mode', CurrentRequest::get()->query->get('mode')) ?? '') == "remove") {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    // Scope the dispense mutation to the session patient so the request-supplied
    // delete_id cannot reach dispense rows outside the opened chart.
    $query = "DELETE FROM form_eye_mag_dispense where id=? AND pid=?";
    QueryUtils::sqlStatementThrowException($query, [CurrentRequest::get()->request->get('delete_id', CurrentRequest::get()->query->get('delete_id')), $pid]);
    echo xlt('Prescription successfully removed.');
    exit;
}

if ((CurrentRequest::get()->request->get('RXTYPE', CurrentRequest::get()->query->get('RXTYPE')) ?? '') && (CurrentRequest::get()->request->get('save_pdf', CurrentRequest::get()->query->get('save_pdf')) ?? '') !== '1') {
    //store any changed fields
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    // Scope the dispense mutation to the session patient (see remove branch above).
    $query = "UPDATE form_eye_mag_dispense set RXTYPE=? where id=? AND pid=?";
    QueryUtils::sqlStatementThrowException($query, [CurrentRequest::get()->request->get('RXTYPE', CurrentRequest::get()->query->get('RXTYPE')), CurrentRequest::get()->request->get('id', CurrentRequest::get()->query->get('id')), $pid]);
    exit;
}

    $isPdfRequest = (string) (CurrentRequest::get()->request->get('save_pdf', CurrentRequest::get()->query->get('save_pdf')) ?? '') === '1';
if (!$isPdfRequest) {
    formHeader("OpenEMR Eye: " . text($prov_data['facility']));
}

// Pre-initialize variables that the REFTYPE branches below populate selectively.
// Each REFTYPE (W / AR / MR / CR / CTL) sets a different subset, but the form
// markup further down reads them all unconditionally, so default everything to ''.
$REFTYPE = '';
$RXTYPE = '';
$Single = '';
$Bifocal = '';
$Trifocal = '';
$Progressive = '';
$ODSPH = '';
$ODCYL = '';
$ODAXIS = '';
$ODPRISM = '';
$ODADD = '';
$ODADD2 = '';
$ODMIDADD = '';
$ODBC = '';
$ODDIAM = '';
$ODVA = '';
$OSSPH = '';
$OSCYL = '';
$OSAXIS = '';
$OSPRISM = '';
$OSADD = '';
$OSADD2 = '';
$OSMIDADD = '';
$OSBC = '';
$OSDIAM = '';
$OSVA = '';
$ODMPDD = '';
$OSMPDD = '';
$COMMENTS = '';
$CTLBRANDOD = '';
$CTLBRANDOS = '';
$CTLMANUFACTUREROD = '';
$CTLMANUFACTUREROS = '';
$CTLSUPPLIEROD = '';
$CTLSUPPLIEROS = '';
$rxTypeLabel = '';
$insert_this_id = null;
// The print/save-PDF pass renders a plain-text copy of the lens options below;
// the interactive dialog keeps its editable selects and checkboxes.

// Parsed once here; $REFTYPE stays a string because the form posts it back verbatim.
// Anything that is not a string (REFTYPE[]=W) is treated as absent rather than
// flowing on to be echoed into the form markup.
$requestedRefType = CurrentRequest::get()->request->get('REFTYPE', CurrentRequest::get()->query->get('REFTYPE')) ?? '';
if (!is_string($requestedRefType)) {
    $requestedRefType = '';
}
$refType = RefType::tryFrom($requestedRefType);

// A REFTYPE the form doesn't recognize used to reach the dispense insert below
// with every field still at its blank default, writing an empty prescription
// record. Only a known refraction method gets that far.
if ($refType !== null) {
    $REFTYPE = $refType->value;

    // Map the lens type to a display string and set the corresponding checkbox
    // state. The dialog opens with the numeric rx_type code from the Eye Form,
    // but its own radios (and the print/save-PDF POST) carry the case name in
    // RXTYPE. The posted label is the provider's current choice, so it wins over
    // the code in the query string; otherwise printing would revert the Rx to
    // whatever the Eye Form held when the dialog opened.
    $requestedRxType = CurrentRequest::get()->request->get('rx_type', CurrentRequest::get()->query->get('rx_type')) ?? '';
    $rxType = is_string($requestedRxType) ? RxType::tryFrom($requestedRxType) : null;
    $postedRxTypeLabel = CurrentRequest::get()->request->get('RXTYPE');
    if (is_string($postedRxTypeLabel)) {
        $rxType = RxType::fromLabel($postedRxTypeLabel) ?? $rxType;
    }

    $rxType ??= RxType::DEFAULT;
    $RXTYPE = $rxType->name;

    $Single = RxType::Single->checkedAttribute($rxType);
    $Bifocal = RxType::Bifocal->checkedAttribute($rxType);
    $Trifocal = RxType::Trifocal->checkedAttribute($rxType);
    $Progressive = RxType::Progressive->checkedAttribute($rxType);
    // mPDF cannot show which radio is checked; the printed Rx needs the
    // selected lens type as plain text.
    $rxTypeLabel = match ($rxType) {
        RxType::Single => xlt('Single'),
        RxType::Bifocal => xlt('Bifocal'),
        RxType::Trifocal => xlt('Trifocal'),
        RxType::Progressive => xlt('Prog.{{Progressive lenses}}'),
    };

    $id = CurrentRequest::get()->request->get('id', CurrentRequest::get()->query->get('id')) ?? null;
    $table_name = "form_eye_mag";
    $encounter = !(CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter')) ?? '') ? $session->get('encounter') : CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter'));



    $prefix = $refType->columnPrefix();
    if ($prefix === null) {
        // A wearing prescription re-prescribes the patient's current glasses, so
        // it is read back out of form_eye_mag_wearing rather than the refraction.
        // We have rx_number 1-5 to process...
        $wearingRow = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT *
            FROM form_eye_mag_wearing
            WHERE
                ENCOUNTER = ?
                AND FORM_ID = ?
                AND PID = ?
                AND RX_NUMBER = ?
            SQL,
            [$encounter, CurrentRequest::get()->request->get('form_id', CurrentRequest::get()->query->get('form_id')), $pid, CurrentRequest::get()->request->get('rx_number', CurrentRequest::get()->query->get('rx_number'))],
        );

        // A field the wearing prescription does not carry reads null, so the
        // dispense insert below leaves it out rather than recording it blank.
        $wearing = EyeFormData::textRow(EyeFormData::row($wearingRow));
        $ODSPH = $wearing['ODSPH'] ?? null;
        $ODAXIS = $wearing['ODAXIS'] ?? null;
        $ODCYL = $wearing['ODCYL'] ?? null;
        $OSSPH = $wearing['OSSPH'] ?? null;
        $OSCYL = $wearing['OSCYL'] ?? null;
        $OSAXIS = $wearing['OSAXIS'] ?? null;
        $COMMENTS = $wearing[$refType->commentsColumn()] ?? ($wearing['COMMENTS'] ?? null);
        $ODMIDADD = $wearing['ODMIDADD'] ?? null;
        $ODADD2 = $wearing['ODADD'] ?? null;
        $OSMIDADD = $wearing['OSMIDADD'] ?? null;
        $OSADD2 = $wearing['OSADD'] ?? null;

        // Over Refraction (OR) is attached to a specific Wear Rx: add OR delta to the W values.
        $orAxisChangeOD = false;
        $orAxisChangeOS = false;
        if ($refType === RefType::OR) {
            $round025 = (static fn(float $n): float => round($n / 0.25) * 0.25);
            $fmtVal = static function (float $n) use ($round025): string {
                $n = $round025($n);
                if (abs($n) < 0.00001) {
                    $n = 0.0;
                }
                $s = number_format(abs($n), 2, '.', '');
                if ($n > 0) {
                    return '+' . $s;
                }
                if ($n < 0) {
                    return '-' . $s;
                }
                return '0.00';
            };
            $orAdd = static function ($base, $delta) use ($fmtVal): ?string {
                $b = trim(EyeFormData::text($base));
                $d = trim(EyeFormData::text($delta));
                if ($d === '' || !is_numeric($d)) {
                    return $b === '' ? null : $b;
                }
                $bv = ($b === '' || !is_numeric($b)) ? 0.0 : (float)$b;
                return $fmtVal($bv + (float)$d);
            };
            $orParsePrism = static function ($v): array {
                $h = 0.0;
                $vt = 0.0;
                $has = false;
                $s = strtoupper(trim(EyeFormData::text($v)));
                if ($s === '') {
                    return ['h' => 0.0, 'v' => 0.0, 'has' => false];
                }
                if (Preg::matchAll('/([+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*(BI|BO|BU|BD)/', $s, $m) > 0) {
                    foreach ($m[1] as $idx => $rawAmt) {
                        $amt = (float) $rawAmt;
                        $base = $m[2][$idx];
                        $has = true;
                        if ($base === 'BI') {
                            $h += $amt;
                        } elseif ($base === 'BO') {
                            $h -= $amt;
                        } elseif ($base === 'BU') {
                            $vt += $amt;
                        } elseif ($base === 'BD') {
                            $vt -= $amt;
                        }
                    }
                } elseif (is_numeric($s)) {
                    $has = true;
                    $h = (float) $s;
                }
                return ['h' => $h, 'v' => $vt, 'has' => $has];
            };
            $orFmtPrismAmt = static function (float $n): string {
                $a = round(abs($n) * 100) / 100;
                $out = number_format($a, 2, '.', '');
                $out = Preg::replace('/\.00$/', '', $out);
                return Preg::replace('/(\.\d)0$/', '$1', $out);
            };
            $orAddPrism = static function ($base, $delta) use ($orParsePrism, $orFmtPrismAmt): string {
                $d = $orParsePrism($delta);
                $b = trim(EyeFormData::text($base));
                if (!$d['has']) {
                    return $b;
                }
                $bp = $orParsePrism($b);
                $h = $bp['h'] + $d['h'];
                $vt = $bp['v'] + $d['v'];
                $parts = [];
                if (abs($h) > 0.00001) {
                    $parts[] = $orFmtPrismAmt($h) . ' ' . ($h > 0 ? 'BI' : 'BO');
                }
                if (abs($vt) > 0.00001) {
                    $parts[] = $orFmtPrismAmt($vt) . ' ' . ($vt > 0 ? 'BU' : 'BD');
                }
                return implode(' ', $parts);
            };
            $orSphCyl = static function ($sph, $cyl, $axis, $dSph, $dCyl, $dAxis) use ($round025): array {
                $sphRaw = trim(EyeFormData::text($sph));
                $cylRaw = trim(EyeFormData::text($cyl));
                $dSphRaw = trim(EyeFormData::text($dSph));
                $dCylRaw = trim(EyeFormData::text($dCyl));
                $dAxisRaw = trim(EyeFormData::text($dAxis));
                $axisRaw = trim(EyeFormData::text($axis));
                if ($sphRaw === '' && $cylRaw === '' && $dSphRaw === '' && $dCylRaw === '' && $dAxisRaw === '') {
                    return ['', '', '', false];
                }
                $dCylIsDelta = ($dCylRaw !== '' && is_numeric($dCylRaw));
                if (($dSphRaw === '' || !is_numeric($dSphRaw)) && !$dCylIsDelta) {
                    // No sphere or cylinder change: axis/prism/add-only over-refractions
                    // keep the wear refraction instead of perturbing the cylinder vector.
                    return [$sphRaw, $cylRaw, $axisRaw, false];
                }
                $sph = is_numeric($sphRaw) ? (float)$sphRaw : 0.0;
                $cyl = is_numeric($cylRaw) ? (float)$cylRaw : 0.0;
                $axis = is_numeric($axisRaw) ? (float)$axisRaw : 0.0;
                // A blank OR sphere means no sphere delta; cylinder/axis-only
                // over-refractions still process against the wear values.
                $dSph = ($dSphRaw === '') ? 0.0 : (float)$dSphRaw;
                $dCyl = is_numeric($dCylRaw) ? (float)$dCylRaw : 0.0;
                $dAxis = is_numeric($dAxisRaw) ? (float)$dAxisRaw : $axis;
                $sameAxis = (abs(fmod(abs($axis - $dAxis), 180.0)) < 0.00001);
                $axisChanged = false;
                if ($sameAxis) {
                    $S = $round025($sph + $dSph);
                    $C = $round025($cyl + $dCyl);
                    $A = $axis;
                } else {
                    $toVec = static function (float $S, float $C, float $A): array {
                        $r = deg2rad($A);
                        return [$S + $C / 2, -($C / 2) * cos(2 * $r), -($C / 2) * sin(2 * $r)];
                    };
                    [$M1,$J01,$J451] = $toVec($sph, $cyl, $axis);
                    [$M2,$J02,$J452] = $toVec($dSph, $dCyl, $dAxis);
                    $M = $M1 + $M2;
                    $J0 = $J01 + $J02;
                    $J45 = $J451 + $J452;
                    $Craw = -2 * sqrt($J0 * $J0 + $J45 * $J45);
                    $Sraw = $M - $Craw / 2;
                    $Araw = (abs($Craw) < 0.00001) ? $axis : rad2deg(atan2($J45, $J0) / 2);
                    if ($Araw < 0) {
                        $Araw += 180;
                    }
                    if ($Araw >= 180) {
                        $Araw -= 180;
                    }
                    $C = $round025($Craw);
                    $S = $round025($Sraw);
                    $A = (int)round($Araw);
                    // Keep the sphere the vector sum produced. Re-deriving it as
                    // sph+dSph discards the cylinder contribution and disagreed
                    // with the JS implementation.
                    $axisChanged = ((int)round($axis) !== (int)round($A)) || (abs($C - $round025($cyl)) > 0.00001);
                }
                if (abs($C) < 0.00001) {
                    $C = 0.0;
                    $A = 0;
                    $axisChanged = false;
                }
                // Preserve wear/preferred cylinder sign convention.
                $prefSign = 0;
                if (abs($cyl) > 0.00001) {
                    $prefSign = ($cyl > 0) ? 1 : -1;
                } elseif (abs($dCyl) > 0.00001) {
                    $prefSign = ($dCyl > 0) ? 1 : -1;
                }
                if ($prefSign !== 0 && abs($C) > 0.00001 && (($C > 0) ? 1 : -1) !== $prefSign) {
                    $S = $round025($S + $C);
                    $C = $round025(-$C);
                    $A = (int)round($A + 90);
                    if ($A >= 180) {
                        $A -= 180;
                    }
                    if ($A < 0) {
                        $A += 180;
                    }
                    $axisChanged = true;
                }
                    $fmt = static function (float $n) use ($round025): string {
                        $n = $round025($n);
                        if (abs($n) < 0.00001) {
                            $n = 0.0;
                        }
                        $s = number_format(abs($n), 2, '.', '');
                        if ($n > 0) {
                            return '+' . $s;
                        }
                        if ($n < 0) {
                            return '-' . $s;
                        }
                        return '0.00';
                    };
                $cStr = '';
                $aStr = '';
                if (abs($C) > 0.00001) {
                    $cStr = $fmt($C);
                    // Axis 0 and 180 are the same meridian; render a nonzero
                    // cylinder's axis as 180 rather than blank.
                    $axisDeg = ((int) round($A)) % 180;
                    if ($axisDeg === 0) {
                        $axisDeg = 180;
                    }
                    $aStr = str_pad((string) $axisDeg, 3, '0', STR_PAD_LEFT);
                } elseif (!is_numeric($cylRaw)) {
                    // Plano cylinder written as SPH on the wearing Rx stays SPH in the final.
                    $cStr = $cylRaw;
                }
                return [$fmt($S), $cStr, $aStr, $axisChanged];
            };
            $orHasAny = static function (string $side) use ($wearing): bool {
                foreach (['SPH','CYL','AXIS','ADD','MIDADD','PRISM','VA','NEARVA'] as $suffix) {
                    if (trim((string)($wearing['OR' . $side . $suffix] ?? '')) !== '') {
                        return true;
                    }
                }
                return false;
            };
            $orOdHas = $orHasAny('OD');
            $orOsHas = $orHasAny('OS');
            [$ODSPH,$ODCYL,$ODAXIS,$orAxisChangeOD] = $orSphCyl($ODSPH, $ODCYL, $ODAXIS, $wearing['ORODSPH'] ?? '', $wearing['ORODCYL'] ?? '', $wearing['ORODAXIS'] ?? '');
            [$OSSPH,$OSCYL,$OSAXIS,$orAxisChangeOS] = $orSphCyl($OSSPH, $OSCYL, $OSAXIS, $wearing['OROSSPH'] ?? '', $wearing['OROSCYL'] ?? '', $wearing['OROSAXIS'] ?? '');
            if ($orOdHas) {
                $ODADD2 = $orAdd($ODADD2, $wearing['ORODADD'] ?? '');
                $ODMIDADD = $orAdd($ODMIDADD, $wearing['ORODMIDADD'] ?? '');
            }
            if ($orOsHas) {
                $OSADD2 = $orAdd($OSADD2, $wearing['OROSADD'] ?? '');
                $OSMIDADD = $orAdd($OSMIDADD, $wearing['OROSMIDADD'] ?? '');
            }
            $COMMENTS = trim((string)($wearing['ORCOMMENTS'] ?? '')) !== '' ? $wearing['ORCOMMENTS'] : $COMMENTS;
        }

        // The extended Wear view's prism, monocular PDs and binocular PD
        // (distance/near) travel with the duplicate dispense so the
        // printed Rx carries the same lens data as the original.
        $ODHPD  = $wearing['ODHPD'] ?? '';
        $ODHBASE = $wearing['ODHBASE'] ?? '';
        $ODVPD  = $wearing['ODVPD'] ?? '';
        $ODVBASE = $wearing['ODVBASE'] ?? '';
        $OSHPD  = $wearing['OSHPD'] ?? '';
        $OSHBASE = $wearing['OSHBASE'] ?? '';
        $OSVPD  = $wearing['OSVPD'] ?? '';
        $OSVBASE = $wearing['OSVBASE'] ?? '';
        $ODPRISM = trim(EyeFormData::text($wearing['ODPRISM'] ?? '')) ?: trim(trim($ODHPD . ' ' . $ODHBASE) . ' ' . trim($ODVPD . ' ' . $ODVBASE));
        $OSPRISM = trim(EyeFormData::text($wearing['OSPRISM'] ?? '')) ?: trim(trim($OSHPD . ' ' . $OSHBASE) . ' ' . trim($OSVPD . ' ' . $OSVBASE));
        if ($refType === RefType::OR) {
            $orOdPrism = trim((string)($wearing['ORODPRISM'] ?? ''));
            $orOsPrism = trim((string)($wearing['OROSPRISM'] ?? ''));
            if ($orOdHas && $orOdPrism !== '') {
                $ODPRISM = $orAddPrism($ODPRISM, $orOdPrism);
                if ($ODPRISM === '') {
                    // Explicit zero after the delta: clear the legacy
                    // components so the display fallback cannot resurrect
                    // the pre-delta prism.
                    $ODHPD = '';
                    $ODHBASE = '';
                    $ODVPD = '';
                    $ODVBASE = '';
                }
            }
            if ($orOsHas && $orOsPrism !== '') {
                $OSPRISM = $orAddPrism($OSPRISM, $orOsPrism);
                if ($OSPRISM === '') {
                    $OSHPD = '';
                    $OSHBASE = '';
                    $OSVPD = '';
                    $OSVBASE = '';
                }
            }
        }
        $ODMPDD = $wearing['ODMPDD'] ?? '';
        $ODMPDN = $wearing['ODMPDN'] ?? '';
        $OSMPDD = $wearing['OSMPDD'] ?? '';
        $OSMPDN = $wearing['OSMPDN'] ?? '';
        $BPDD   = $wearing['BPDD'] ?? '';
        $BPDN   = $wearing['BPDN'] ?? '';
        // Include selected Wear Rx PD values in candidate/highest logic.
        foreach (['BPDD','BPDN'] as $pdKey) {
            $v = trim((string)($wearing[$pdKey] ?? ''));
            if ($v !== '' && is_numeric($v)) {
                $pdCandidates[] = (float)$v;
            }
        }
        foreach ([['ODMPDD','OSMPDD'],['ODMPDN','OSMPDN']] as $pair) {
            $a = trim(EyeFormData::text($wearing[$pair[0]] ?? ''));
            $b = trim(EyeFormData::text($wearing[$pair[1]] ?? ''));
            if ($a !== '' && $b !== '' && is_numeric($a) && is_numeric($b)) {
                $pdCandidates[] = (float)$a + (float)$b;
            }
        }
        $pdCandidates = array_values(array_unique($pdCandidates));
        $pdHighestRecorded = count($pdCandidates) > 1;
        if ($pdCandidates !== []) {
            $bestPd = max($pdCandidates);
            $BPDD = rtrim(rtrim(number_format($bestPd, 2, '.', ''), '0'), '.');
            $data['BPDD'] = $BPDD;
        }

        // Lens material/treatments travel with the duplicate dispense from the
        // SAME wear row (selected by rx_number above) — never row 1. The
        // generic Wear fallback earlier only covers non-W paths. Values picked
        // in this dialog and posted with the print request must win over the
        // stored wear row, or the saved PDF loses the selections.
        if (!$hasPostedLensMaterial) {
            $LENS_MATERIAL = $wearing['LENS_MATERIAL'] ?? '';
        }
        if (!$hasPostedLensTreatments) {
            $LENS_TREATMENTS = $wearing['LENS_TREATMENTS'] ?? '';
        }

        // do LT and Lens materials
    } else {
        // Every refraction stores the same eight measurements on the joined
        // record under its own column prefix, so the method picks the columns
        // instead of a branch per method.
        $ODSPH      = $data[$prefix . 'ODSPH'];
        $ODAXIS     = $data[$prefix . 'ODAXIS'];
        $ODCYL      = $data[$prefix . 'ODCYL'];
        $ODPRISM    = $data[$prefix . 'ODPRISM'];
        $OSSPH      = $data[$prefix . 'OSSPH'];
        $OSCYL      = $data[$prefix . 'OSCYL'];
        $OSAXIS     = $data[$prefix . 'OSAXIS'];
        $OSPRISM    = $data[$prefix . 'OSPRISM'];
        $COMMENTS   = $data[$refType->commentsColumn()];
        $ODHPD = $ODPRISM ?? '';
        $OSHPD = $OSPRISM ?? '';
        $ODHBASE = $data[$prefix . 'ODBASE'] ?? '';
        $OSHBASE = $data[$prefix . 'OSBASE'] ?? '';

        if ($refType->hasAddPower()) {
            $ODADD2 = $data[$prefix . 'ODADD'];
            $OSADD2 = $data[$prefix . 'OSADD'];
        }

        // A contact lens is fitted, not just refracted, so it carries the lens
        // geometry and the brand/supplier list selections as well.
        if ($refType->isContactLens()) {
            $ODBC       = $data[$prefix . 'ODBC'];
            $ODDIAM     = $data[$prefix . 'ODDIAM'];
            $ODADD      = $data[$prefix . 'ODADD'];
            $ODVA       = $data[$prefix . 'ODVA'];

            $OSBC       = $data[$prefix . 'OSBC'];
            $OSDIAM     = $data[$prefix . 'OSDIAM'];
            $OSADD      = $data[$prefix . 'OSADD'];
            $OSVA       = $data[$prefix . 'OSVA'];

            $CTLMANUFACTUREROD  = $data[$prefix . 'MANUFACTUREROD'] ?? '';
            $CTLMANUFACTUREROS  = $data[$prefix . 'MANUFACTUREROS'] ?? '';
            $CTLSUPPLIEROD      = $data[$prefix . 'SUPPLIEROD'] ?? '';
            $CTLSUPPLIEROS      = $data[$prefix . 'SUPPLIEROS'] ?? '';
            $CTLBRANDOD         = $data[$prefix . 'BRANDOD'] ?? '';
            $CTLBRANDOS         = $data[$prefix . 'BRANDOS'] ?? '';
        }
    }

    // Single-vision lenses carry no near or intermediate add. The dialog hides
    // those controls for Single, so their values must not leak into the
    // dispense row (the inputs stay populated so switching Rx type still works).
    $singleVision = $rxType === RxType::Single;

    //Since we selected the Print Icon, we must be dispensing this - add to dispensed table now.
    // Skip for save_pdf: that only renders/saves the PDF and doesn't dispense.
    // Skip for render_only refreshes (asset editor reloads): keep the
    // original dispense row instead of inserting a duplicate per refresh.
    $isRenderOnlyRefresh = (string) (CurrentRequest::get()->request->get('render_only', CurrentRequest::get()->query->get('render_only')) ?? '') === '1';
    if ($isRenderOnlyRefresh) {
        $insert_this_id = EyeFormData::integer($id ?? 0) ?: null;
    } elseif (!$isPdfRequest) {
        $table_name      = "form_eye_mag_dispense";
        $dispense_fields = QueryUtils::listTableFields($table_name);
        $fields          = [];

        if (count($dispense_fields) > 0) {
        //exclude critical columns/fields, define below as needed
            $reserved = ['id', 'pid', 'user', 'groupname', 'authorized', 'activity', 'RXTYPE', 'REFDATE', 'date'];
            foreach ($dispense_fields as $dispense_field) {
                if (in_array($dispense_field, $reserved, true)) {
                    continue;
                }
                if (isset(${$dispense_field})) {
                    $fields[$dispense_field] = ${$dispense_field};
                }
            }

            // The near ADD control is ODADD2/OSADD2 while the dispense column
            // is ODADD/OSADD (the contact-lens add keeps its own column). The
            // mid ADD is ODMIDADD on both sides. Map them so over-refraction
            // and wear additions reach the dispensed record.
            if (!$refType->isContactLens()) {
                $fields['ODADD'] = EyeFormData::text($singleVision ? '' : $ODADD2);
                $fields['OSADD'] = EyeFormData::text($singleVision ? '' : $OSADD2);
            }
            $fields['ODMIDADD'] = EyeFormData::text($singleVision ? '' : $ODMIDADD);
            $fields['OSMIDADD'] = EyeFormData::text($singleVision ? '' : $OSMIDADD);

            $fields['RXTYPE'] = $RXTYPE;
            $fields['REFDATE'] = $data['date'];
            $insert_this_id = formSubmit($table_name, $fields, $form_id, $session->get('userauthorized'));
        }
    }
}

if (CurrentRequest::get()->request->get('dispensed', CurrentRequest::get()->query->get('dispensed')) ?? '') {
    $dispensed = QueryUtils::fetchRecords(
        'SELECT * FROM form_eye_mag_dispense WHERE pid = ? ORDER BY date DESC',
        [$pid],
    );
    ?><html>
    <title><?php echo xlt('Rx Dispensed History'); ?></title>
    <head>

        <?php Header::setupHeader(['opener', 'pure', 'jscolor']); ?>

        <link rel="stylesheet" href="../../forms/<?php echo $form_folder; ?>/css/style.css?<?php echo attr(QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>" type="text/css">

    <style>
        @page { size: letter; margin: 0.35in; }
        .rx-form-wrap { text-align: center; }
        .rx-form-wrap > table { margin: 0 auto !important; width: auto !important; }
        .rx-prescription-panel {
            width: auto !important;
            max-width: 95%;
            margin: 0 auto !important;
            display: table;
            background: #fff;
            border: 1px solid #cfcfcf;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            padding: 22px 26px;
        }
        .rx-options-block {
            display: inline-block;
            text-align: left !important;
            margin: 0 auto;
        }
        .rx-options-block,
        .rx-options-block label,
        .rx-options-block div,
        .rx-options-block span {
            text-align: left !important;
        }
        /* Print-only rows are hidden on the interactive screen; shown on print/PDF. */
        .rx-print-only { display: none; }
        .rx-print-only-cell { display: none; }
        /* Screen-only controls stay visible on screen, hidden on print/PDF. */
        .rx-screen-only { display: table-row; }
        /* Screen breathing room: the panel sat tight against its border,
           especially at the top header row and the lens controls at the
           bottom. Print rules override these with !important. */
        #SpectacleRx tr:first-child td, #CTLRx tr:first-child td { padding-top: 6px; }
        #SpectacleRx tr.rx-screen-only td, #CTLRx tr.rx-screen-only td { padding-top: 6px; padding-bottom: 6px; }
        @media print {
            html, body { background: #fff !important; color: #000 !important; font-size: 11px !important; font-family: 'Liberation Sans', Arial, Helvetica, sans-serif !important; }
            .rx-form-wrap, .rx-form-wrap > table { text-align: center !important; width: 100% !important; margin: 14px auto 0 !important; }
            .eye-report-header { width: 5.2in !important; max-width: 96% !important; margin: 14px auto 0 !important; }
            .rx-print-only { display: table-row !important; }
            .rx-print-only td { text-align: center !important; }
            .rx-print-only-cell { display: table-cell !important; }
            #SpectacleRx { table-layout: auto !important; }
            #SpectacleRx tr.rx-colhead td { width: auto !important; }
            .rx-screen-only { display: none !important; }
            #SpectacleRx td.rx-print-hide-col, #CTLRx td.rx-print-hide-col, #SpectacleRx td.rx-pd-cell { display: none !important; }
            #SpectacleRx td.rx-prism-col { display: table-cell !important; }
            #rxPrintPdVal { display: inline-block; border: 1px solid #999999 !important; border-radius: 6px !important; padding: 2px 12px !important; background-color: #ffffff !important; }
            #rxPrintMaterialVal { display: block; text-align: left; }
            #SpectacleRx .rx-type-title { text-align: right !important; text-decoration: none !important; }
            .rx-print-treat-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 18px; text-align: left; }
            .no-print, .btn-print, .btn { display: none !important; }
            .borderShadow, .bordershadow, .rx-prescription-panel {
                box-shadow: none !important;
                border: 1px solid #555 !important;
                background: #fff !important;
                width: 5.2in !important;
                max-width: 96% !important;
                padding: 22px 30px 26px !important;
                border-radius: 14px !important;
                margin: 0 auto !important;
                display: table !important;
            }
            #SpectacleRx hr, #CTLRx hr { display: none !important; }
            input[type="text"], textarea, select {
                border: 1px solid #999999 !important;
                border-radius: 6px !important;
                box-shadow: none !important;
                background-color: #ffffff !important;
                resize: none !important;
                color: #000 !important;
                font-size: 11px !important;
            }
            input[type="radio"], input[type="checkbox"] { color: #000 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .dispense-treatment-list { display: grid !important; text-align: left !important; }
            select { background: #fff !important; color: #000 !important; font-size: 11px !important; }
            .btn, .btn-print { border: 1px solid #000 !important; background: #fff !important; color: #000 !important; }
            a { color: #000 !important; text-decoration: none !important; }
            table { padding: 2px !important; }
            .refraction td { font-size: 13px !important; padding: 5px 6px !important; }
            #SpectacleRx tr:first-child td, #CTLRx tr:first-child td { font-size: 15pt !important; font-weight: bold; padding-top: 10pt !important; }
            #Spectacle { page-break-inside: avoid; }
            br { line-height: 0.8; }
        }
    </style>

        <style>
            .title {
                font-size:1em;
                position:absolute;
                right:10px;
                top:30px;
                font-size: 1em;
            }
            .refraction {
                width:95%;
                display: -moz-stack;
                vertical-align: middle;
                min-height:unset;
            }
            .refraction td {
                text-align:center;
                font-size:12px;
                width:0.9in;
                vertical-align: text-middle;
                text-decoration: unset;
            }
            table {
                font-size: 1.0em;
                padding: 12px;
                color: black;
                vertical-align: text-top;
            }

            input[type=text] {
                text-align: center;
                width: 60px;
            }

            .refraction b {
                font-weight: bold;
            }

            .refraction td.right {
                text-align: right;
                text-decoration: unset;
                width: 0.7in;
                vertical-align: middle;    font-size:12px;
            }

            .refraction td.left {
                vertical-align: middle;
                text-align: left;
                font-size:12px;
            }

            .right {
                text-align: right;
                vertical-align: middle;}

            .left {
                vertical-align: middle;
                text-align: left;
            }

            .title {
                font-size: 0.9em;
                font-weight: normal;
            }

            .bold {
                font-weight: 600;
            }

            input {
                width: 60px;
            }

            input[type="radio"] {
                width: 15px;
            }
        input[type="checkbox"] {
            width: 20px;
        }
            .underline {
                text-decoration:underline !important
            }
            #CTLODQUANTITY, #CTLOSQUANTITY {
                width: 300px;
            }
        </style>
        <script language="JavaScript">
        <?php
        require_once($srcdir . "/restoreSession.php");  ?>

            function delete_me(delete_id) {
                top.restoreSession();
                var url = "../../forms/eye_mag/SpectacleRx.php";
                $.ajax({
                           type: 'POST',
                           url: url,
                           data: {
                               mode: 'remove',
                               delete_id: delete_id,
                               dispensed: '1',
                               csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                           } // our data object
                       }).done(function (o) {
                    $('#RXID_' + delete_id).hide();
                    alert(o);
                });
            }

        </script>
    </head>
    <?php echo report_header(EyeFormData::text($pid), "web"); ?>
    <div class="row">
        <div class="col-sm-8 offset-sm-2 text-center m-3">
            <table>
                <tr>
                    <td colspan="2"><h4 class="underline"><?php echo xlt('Rx History'); ?></h4></td>
                </tr>
                <?php
                if (count($dispensed) === 0) {
                    echo "<tr><td colspan='2' class='text-center p-3' style='font-size:1.2em;'>" . xlt('There are no Glasses or Contact Lens Presciptions on file for this patient') . "</td></tr>";
                }
                ?>
            </table>
            <?php
            $i = 0;
            foreach ($dispensed as $row) {
                $i++;
                // The dispense table records the lens type by name, so it reads
                // back through fromLabel() rather than the numeric-code tryFrom().
                $rowRxType = is_string($row['RXTYPE']) ? RxType::fromLabel($row['RXTYPE']) : null;
                $Single = RxType::Single->checkedAttribute($rowRxType);
                $Bifocal = RxType::Bifocal->checkedAttribute($rowRxType);
                $Trifocal = RxType::Trifocal->checkedAttribute($rowRxType);
                $Progressive = RxType::Progressive->checkedAttribute($rowRxType);

                $rowRefType = is_string($row['REFTYPE']) ? RefType::tryFrom($row['REFTYPE']) : null;

                $row['date'] = oeFormatShortDate(date('Y-m-d', strtotime(EyeFormData::text($row['date']))));
                if ($rowRefType?->isContactLens()) {
                    $expir = date("Y-m-d", strtotime($CTL_expir, strtotime(EyeFormData::text($row['REFDATE']))));
                } else {
                    $expir = date("Y-m-d", strtotime($RX_expir, strtotime(EyeFormData::text($row['REFDATE']))));
                }
                $expir_date = oeFormatShortDate($expir);
                $row['REFDATE'] = oeFormatShortDate($row['REFDATE']);

                ?>
                    <div class="position-relative text-center mt-2 mb-2 mx-auto" id="RXID_<?php echo attr($row['id']); ?>">
                        <i class="float-right fas fa-times"
                           onclick="delete_me(<?php echo attr(js_escape(EyeFormData::text($row['id']))); ?>);"
                           title="<?php echo xla('Remove this Prescription from the list of RXs dispensed'); ?>"></i>
                        <div class="table-responsive">
                            <table class="table mt-1 mb-1 mx-auto">
                                <tr>
                                    <td class="text-right align-middle font-weight-bold" style="width:250px;">
                                        <?php echo xlt('RX Print Date'); ?>:
                                    </td>
                                    <td>&nbsp;&nbsp;<?php echo text($row['date']); ?></td>
                                </tr>
                                <tr>
                                    <td class="text-right align-middle font-weight-bold">
                                        <?php echo xlt('Visit Date'); ?>:
                                    </td>
                                    <td>&nbsp;&nbsp;<?php echo text($row['REFDATE']); ?></td>
                                </tr>
                                <tr>
                                    <td class="text-right align-middle font-weight-bold">
                                        <?php echo xlt('Expiration Date'); ?>:
                                    </td>
                                    <td>&nbsp;&nbsp;<?php echo text($expir_date); ?></td>
                                </tr>

                                <tr>
                                    <td class="text-right align-middle font-weight-bold"><?php echo xlt('Refraction Method'); ?>:</td>
                                    <td>&nbsp;&nbsp;<?php
                                    echo $rowRefType?->displayName() ?? text($row['REFTYPE']); ?>
                                        <input type="hidden" name="REFTYPE" value="<?php echo attr($row['REFTYPE']); ?>"/>
                                    </td>
                                </tr>
                                <?php
                                $matValue = trim(EyeFormData::text($row['LENS_MATERIAL'] ?? ''));
                                if ($matValue !== '') {
                                    // Resolve stock option_ids to human titles; fall back to
                                    // the raw value for anything custom-typed.
                                    $matTitle = $matValue;
                                    $matRow = QueryUtils::querySingleRow(
                                        "SELECT title FROM list_options WHERE list_id = 'Eye_Lens_Material' AND option_id = ? AND activity = '1' LIMIT 1",
                                        [$matTitle]
                                    );
                                    if ((bool) ($matRow['title'] ?? null)) {
                                        $matTitle = EyeFormData::text($matRow['title']);
                                    }
                                    ?>
                                <tr>
                                    <td class="text-right align-middle font-weight-bold">
                                        <?php echo xlt('Lens Material'); ?>:
                                    </td>
                                    <td>&nbsp;&nbsp;<?php echo text($matTitle); ?></td>
                                </tr>
                                <?php }
                                $treatShown = [];
                                foreach (explode('|', EyeFormData::text($row['LENS_TREATMENTS'] ?? '')) as $treatOne) {
                                    $treatOne = trim($treatOne);
                                    if ($treatOne === '') {
                                        continue;
                                    }
                                    $treatRow = QueryUtils::querySingleRow(
                                        "SELECT title FROM list_options WHERE list_id = 'Eye_Lens_Treatments' AND option_id = ? AND activity = '1' LIMIT 1",
                                        [$treatOne]
                                    );
                                    $treatShown[] = (bool) ($treatRow['title'] ?? null) ? EyeFormData::text($treatRow['title']) : $treatOne;
                                }
                                if ((bool) ($treatShown)) { ?>
                                <tr>
                                    <td class="text-right align-middle font-weight-bold">
                                        <?php echo xlt('Lens Treatments'); ?>:
                                    </td>
                                    <td>&nbsp;&nbsp;<?php echo text(implode(', ', $treatShown)); ?></td>
                                </tr>
                                <?php } ?>
                                <tr>
                                    <td colspan="2" class="text-center"> <?php
                                    if (!$rowRefType?->isContactLens()) {
                                        $rowOdPrismTxt = $dispensePrismText($row['ODPRISM'] ?? '', $row['ODHPD'] ?? '', $row['ODHBASE'] ?? '', $row['ODVPD'] ?? '', $row['ODVBASE'] ?? '');
                                        $rowOsPrismTxt = $dispensePrismText($row['OSPRISM'] ?? '', $row['OSHPD'] ?? '', $row['OSHBASE'] ?? '', $row['OSVPD'] ?? '', $row['OSVBASE'] ?? '');
                                        $rowHasPrism = $rowOdPrismTxt !== '' || $rowOsPrismTxt !== '';
                                        ?>
                                                <table id="SpectacleRx" name="SpectacleRx" class="refraction" style="top:0px;">
                                                    <tr class="font-weight-bold">
                                                        <td></td>
                                                        <td></td>
                                                        <td class="center font-weight-bold underline"><?php echo xlt('Sph{{Sphere}}'); ?></td>
                                                        <td class="center font-weight-bold underline"><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                                                        <td class="center font-weight-bold underline"><?php echo xlt('Axis{{Axis in a glasses prescription}}'); ?></td>
                                                        <?php if ($rowHasPrism) { ?>
                                                        <td class="center font-weight-bold underline"><?php echo xlt('Prisms'); ?></td>
                                                        <?php } ?>
                                                        <td rowspan="5" class="text-right align-middle font-weight-bold underline" colspan="2"
                                                            style="min-width:100px;">
                                                            <?php echo xlt('Rx Type'); ?><br/><br/>
                                                            <?php echo xlt('Single'); ?>
                                                            <input type="radio" disabled <?php echo attr($Single); ?>><br/>
                                                            <?php echo xlt('Bifocal'); ?>
                                                            <input type="radio" disabled <?php echo attr($Bifocal); ?>><br/>
                                                            <?php echo xlt('Trifocal'); ?>
                                                            <input type="radio" disabled <?php echo attr($Trifocal); ?>><br/>
                                                            <?php echo xlt('Prog.{{Progressive lenses}}'); ?>
                                                            <input type="radio" disabled <?php echo attr($Progressive); ?>><br/>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td class="font-weight-bold text-right" rowspan="2"><?php echo xlt('Distance'); ?></td>
                                                        <td class="font-weight-bold"><?php echo xlt('OD{{right eye}}'); ?></td>
                                                        <td><?php echo text($row['ODSPH']); ?></td>
                                                        <td><?php echo text($row['ODCYL']); ?></td>
                                                        <td><?php echo text($row['ODAXIS']); ?></td>
                                                        <?php if ($rowHasPrism) { ?>
                                                        <td><?php echo text($rowOdPrismTxt); ?></td>
                                                        <?php } ?>
                                                    </tr>
                                                    <tr>
                                                        <td class="font-weight-bold"><?php echo xlt('OS{{left eye}}'); ?></td>
                                                        <td><?php echo text($row['OSSPH']); ?></td>
                                                        <td><?php echo text($row['OSCYL']); ?></td>
                                                        <td><?php echo text($row['OSAXIS']); ?></td>
                                                        <?php if ($rowHasPrism) { ?>
                                                        <td><?php echo text($rowOsPrismTxt); ?></td>
                                                        <?php } ?>
                                                    </tr>
                                                    <tr class="NEAR">
                                                        <td class="text-nowrap" rowspan="2"><span class="font-weight-bold text-decoration-none"><?php echo xlt('ADD'); ?>
                                                                :<br/><?php echo xlt("Mid{{Middle segment in a trifocal glasses prescription}}"); ?>
                                                                /<?php echo xlt("Near"); ?></span></td>
                                                        <td class="font-weight-bold"><?php echo xlt('OD{{right eye}}'); ?></td>
                                                        <td class="WMid"><?php echo text($row['ODMIDADD']); ?></td>
                                                        <td class="WAdd2"><?php echo text($row['ODADD']); ?></td>
                                                    </tr>
                                                    <tr class="NEAR">
                                                        <td class="font-weight-bold"><?php echo xlt('OS{{left eye}}'); ?></td>
                                                        <td class="WMid"><?php echo text($row['OSMIDADD']); ?></td>
                                                        <td class="WAdd2"><?php echo text($row['OSADD']); ?></td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="2" class="up" class="font-weight-bold text-right align-top"
                                                            style="top:0px;"><?php echo xlt('Comments'); ?>
                                                            :
                                                        </td>
                                                        <td colspan="4" class="up text-left"></td>
                                                        <?php echo text($row['CRCOMMENTS']); ?>
                                                        </td>
                                                    </tr>
                                                    <?php if ((bool) ($row['BPDD'] ?? null) || (bool) ($row['BPDN'] ?? null)) { ?>
                                                    <tr>
                                                        <td colspan="2" class="text-right font-weight-bold"><?php echo xlt('PD{{pupillary distance}}'); ?>:</td>
                                                        <td colspan="4" class="text-left"><?php
                                                            echo text($row['BPDD']);
                                                            echo (bool) ($row['BPDN'] ?? null) ? ' (' . xlt('Near') . ' ' . text($row['BPDN']) . ')' : ''; ?>
                                                        </td>
                                                    </tr>
                                                    <?php } ?>
                                                </table>
                                                <?php
                                    } else {
                                        $adds = (bool) ($row['ODADD'] ?? null) || (bool) ($row['OSADD'] ?? null) ? 1 : '';
                                        ?>
                                                <table id="CTLRx" name="CTLRx" class="refraction">
                                                    <tr>
                                                        <td colspan="4"
                                                            class="font-weight-bold text-left align-middle text-uppercase text-top" style="display: flex;
                                                align-items:top"><u><?php echo xlt('Right Lens'); ?></u>
                                                        </td>
                                                    </tr>
                                                    <tr class="font-weight-bold underline">
                                                        <td></td>
                                                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                                                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                                                        <td><?php echo xlt('Axis{{Axis in a glasses prescription}}'); ?></td>
                                                        <td><?php echo xlt('BC{{Base Curve}}'); ?></td>
                                                        <td><?php echo xlt('Diam{{Diameter}}'); ?></td>
                                                <?php
                                                if ($adds) {
                                                    ?>
                                                                <td><?php echo xlt('ADD'); ?></td>
                                                <?php }
                                                ?>
                                                    </tr>
                                                    <tr>
                                                        <td></td>
                                                        <td><?php echo text($row['ODSPH']); ?></td>
                                                        <td><?php echo text($row['ODCYL']); ?></td>
                                                        <td><?php echo text($row['ODAXIS']); ?></td>
                                                        <td><?php echo text($row['ODBC']); ?></td>
                                                        <td><?php echo text($row['ODDIAM']); ?></td>
                                                        <?php
                                                        if ($adds) {
                                                            ?>
                                                                <td><?php echo text($row['ODADD']); ?></td>
                                                        <?php } ?>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="2" class="text-right align-middle font-weight-bold">
                                                            <?php echo xlt('Brand'); ?>: <br />
                                                            <?php echo xlt('Quantity'); ?>: <br />
                                                            <?php echo xlt('Supplier'); ?>: </td>
                                                        <td colspan="5" class="text-left align-middle align-middle align-top" style="padding-left:10px;">
                                                            <?php echo text(getListItemTitle('CTLBrand', $row['CTLBRANDOD'] ?? null) ?: ($row['CTLBRANDOD'] ?? '')); ?>
                                                            <?php
                                                            if (isset($row['CTLMANUFACTUREROD']) && (bool) $row['CTLMANUFACTUREROD']) {
                                                                echo "(" . text(getListItemTitle('CTLManufacturer', $row['CTLMANUFACTUREROD']) ?: $row['CTLMANUFACTUREROD']) . ")";
                                                            } ?>
                                                            <br />
                                                            <?php echo text($row['CTLODQUANTITY']); ?><br />
                                                            <?php echo text(getListItemTitle('CTLSupplier', $row['CTLSUPPLIEROD'] ?? null) ?: ($row['CTLSUPPLIEROD'] ?? '')); ?>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="7">
                                                            <hr />
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="4"
                                                            class="font-weight-bold text-left align-middle text-uppercase text-top d-flex align-items-start">
                                                            <u><?php echo xlt('Left Lens'); ?></u>
                                                        </td>
                                                    </tr>
                                                    <tr class="font-weight-bold underline">
                                                        <td></td>
                                                        <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                                                        <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                                                        <td><?php echo xlt('Axis{{Axis in a glasses prescription}}'); ?></td>
                                                        <td><?php echo xlt('BC{{Base Curve}}'); ?></td>
                                                        <td><?php echo xlt('Diam{{Diameter}}'); ?></td>
                                                        <?php
                                                        if ($adds) {
                                                            ?>
                                                                <td><?php echo xlt('ADD'); ?></td>
                                                        <?php }
                                                        ?>
                                                    </tr>
                                                    <tr>
                                                        <td></td>
                                                        <td><?php echo text($row['OSSPH']); ?></td>
                                                        <td><?php echo text($row['OSCYL']); ?></td>
                                                        <td><?php echo text($row['OSAXIS']); ?></td>
                                                        <td><?php echo text($row['OSBC']); ?></td>
                                                        <td><?php echo text($row['OSDIAM']); ?></td>
                                                        <?php
                                                        if ($adds) {
                                                            ?>
                                                                <td><?php echo text($row['OSADD']); ?></td>
                                                                <?php
                                                        } ?>
                                                    </tr>
                                                    <tr>
                                                        <td colspan="2" class="text-right align-middle font-weight-bold">
                                                            <?php echo xlt('Brand'); ?>: <br />
                                                            <?php echo xlt('Quantity'); ?>: <br />
                                                            <?php echo xlt('Supplier'); ?>: </td>
                                                        <td colspan="5" class="text-left align-middle align-top" style="padding-left:10px;"><?php echo text(getListItemTitle('CTLBrand', $row['CTLBRANDOS'] ?? null) ?: ($row['CTLBRANDOS'] ?? '')); ?>
                                                            <?php
                                                            if (isset($row['CTLMANUFACTUREROS']) && (bool) $row['CTLMANUFACTUREROS']) {
                                                                echo "(" . text(getListItemTitle('CTLManufacturer', $row['CTLMANUFACTUREROS']) ?: $row['CTLMANUFACTUREROS']) . ")";
                                                            } ?>
                                                            <br />
                                                            <?php echo text($row['CTLOSQUANTITY']); ?><br />
                                                            <?php echo text(getListItemTitle('CTLSupplier', $row['CTLSUPPLIEROS'] ?? null) ?: ($row['CTLSUPPLIEROS'] ?? '')); ?>
                                                        </td>
                                                    </tr>
                                                    <?php if ((bool) ($row['COMMENTS'] ?? null)) { ?>
                                                        <tr><td colspan="7"><hr /></td></tr>
                                                        <tr>
                                                            <td colspan="3" class="font-weight-bold text-right align-middle"><?php echo xlt('Comments'); ?>:
                                                            </td>
                                                            <td colspan="3" class="text-left align-middle" style="padding-left:10px;top:0px;">
                                                                <?php echo text($row['COMMENTS']); ?>
                                                            </td>
                                                        </tr>
                                                    <?php } ?>
                                                </table>

                                                <?php
                                    } ?>
                                    </td>
                                </tr>
                            </table>
                        </div>
                        <hr>

                    </div>
                    <?php
            } ?>
        </div>
    </div>
    </body>
        </html>
        <?php
        exit;
}

if ($isPdfRequest) {
    // The saved reprint must show the prescription exactly as the modal
    // sends it (the clinician may have edited fields since the dialog
    // opened). The browser print uses the live DOM; mirror that here by
    // letting the posted snapshot win over the stored exam/Wear values.
    $rxSnapshotFields = [
        'ODSPH', 'ODCYL', 'ODAXIS', 'OSSPH', 'OSCYL', 'OSAXIS',
        'ODADD', 'OSADD', 'ODADD2', 'OSADD2', 'ODMIDADD', 'OSMIDADD',
        'ODPRISM', 'OSPRISM', 'ODHPD', 'ODHBASE', 'ODVPD', 'ODVBASE',
        'OSHPD', 'OSHBASE', 'OSVPD', 'OSVBASE', 'ODVA', 'OSVA',
        'BPDD', 'BPDN', 'COMMENTS',
        'ODSLABOFF', 'OSSLABOFF', 'ODVERTEXDIST', 'OSVERTEXDIST',
    ];
    // Contact lenses post their fields as CTL<side>..., while the panel
    // renders the shared OD/OS variables; map them onto what the PDF shows.
    $rxSnapshotAliases = [
        'CTLODSPH' => 'ODSPH', 'CTLODCYL' => 'ODCYL', 'CTLODAXIS' => 'ODAXIS',
        'CTLODBC' => 'ODBC', 'CTLODDIAM' => 'ODDIAM', 'CTLODADD' => 'ODADD',
        'CTLOSPH' => 'OSSPH', 'CTLOSCYL' => 'OSCYL', 'CTLOSAXIS' => 'OSAXIS',
        'CTLOSBC' => 'OSBC', 'CTLOSDIAM' => 'OSDIAM', 'CTLOSADD' => 'OSADD',
        'CTLODQUANTITY' => 'CTLODQUANTITY', 'CTLOSQUANTITY' => 'CTLOSQUANTITY',
    ];
    foreach (array_merge($rxSnapshotFields, array_keys($rxSnapshotAliases)) as $rxSnapshotField) {
        if (CurrentRequest::get()->request->has($rxSnapshotField)) {
            $rxPostedValue = CurrentRequest::get()->request->get($rxSnapshotField);
            if (is_string($rxPostedValue) || is_numeric($rxPostedValue)) {
                ${$rxSnapshotAliases[$rxSnapshotField] ?? $rxSnapshotField} = EyeFormData::text($rxPostedValue);
            }
        }
    }
    if ($refType?->isContactLens()) {
        // The contact-lens panel reads its comments from CTL_COMMENTS even
        // though the textarea posts as COMMENTS.
        $CTL_COMMENTS = $COMMENTS;
    }
    if (($rxType ?? null) === RxType::Single) {
        // Single vision has no near/intermediate add; the controls are hidden
        // in the dialog, so a stale posted value must not reach the PDF.
        $ODADD2 = '';
        $OSADD2 = '';
        $ODMIDADD = '';
        $OSMIDADD = '';
    }
}

    ob_start();
?>
<html>
<head>
    <?php Header::setupHeader([ 'opener', 'jquery-ui', 'jquery-ui-redmond', 'pure', 'jscolor' ]); ?>
    <link rel="stylesheet" href="../../forms/<?php echo $form_folder; ?>/css/style.css?<?php echo attr(QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>">

    <style>
        .title {
            font-size:1em;
            position:absolute;
            right:10px;
            top:30px;
            font-size: 1em;
        }
        .refraction {
            width:95%;
            display: -moz-stack;
            vertical-align: middle;
            min-height:unset;
        }
        .refraction td {
            text-align:center;
            font-size:12px;
            padding: 4px 8px;
            width:0.35in;
            vertical-align: text-middle;
            text-decoration: unset;
        }
        table {
            font-size: 1.0em;
            padding: 12px;
            color: black;
            vertical-align: text-top;
        }

        input[type=text] {
            text-align: center;
            width: 60px;
            padding: 0.2em 0.4em !important;
        }

        .refraction b {
            font-weight: bold;
        }

        .refraction td.right {
            text-align: right;
            text-decoration: unset;
            width: 0.7in;
            vertical-align: middle;    font-size:12px;
        }

        .refraction td.left {
            vertical-align: middle;
            text-align: left;
            font-size:12px;
        }

        .right {
            text-align: right;
            vertical-align: middle;}

        .left {
            vertical-align: middle;
            text-align: left;
        }

        .title {
            font-size: 0.9em;
            font-weight: normal;
        }

        .bold {
            font-weight: 600;
        }

        input {
            width: 60px;
        }

        input[type="radio"] {
            width: 15px;
        }
        input[type="checkbox"] {
            width: 20px;
        }
        .rx-form-wrap {
            margin: 0 auto;
            max-width: 100%;
            width: auto;
        }
        /* Refraction-panel shape: a content-width vertical card whose height
           follows its content, with a fixed aligned column grid (like the
           Eye Form refraction panels at ~4.3in wide). */
        /* Spacing matches the Eye Form refraction panels (.borderShadow
           padding 6px 10px, .refraction width 4.3in, th padding 2px 8px):
           words sit ~20px from the border, not tight and not sprawling. */
        #SpectacleRx {
            table-layout: fixed;
            width: 4.3in;
            padding: 18px 24px 22px;
            border-radius: 14px;
        }
        #SpectacleRx.rx-cols-7 { width: 5.6in; }
        #CTLRx { padding: 18px 24px 22px; border-radius: 14px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(1) { width: 62px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(2) { width: 40px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(3) { width: 77px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(4) { width: 77px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(5) { width: 77px; }
        #SpectacleRx.rx-cols-6 tr.rx-colhead td:nth-child(6) { width: 80px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(1) { width: 50px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(2) { width: 50px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(3) { width: 72px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(4) { width: 72px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(5) { width: 72px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(6) { width: 72px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(7) { width: 124px; }
        #SpectacleRx.rx-cols-7 tr.rx-colhead td:nth-child(8) { width: 76px; }
        #printbutton { color: #fff !important; background-color: #0d6efd !important; border-color: #0d6efd !important; }
        #printbutton:hover, #printbutton:focus, #printbutton:active, #printbutton:visited { color: #fff !important; background-color: #0b5ed7 !important; border-color: #0a58ca !important; }
        #SpectacleRx input[type="text"].dispense-prism-input {
            box-sizing: border-box;
            min-width: 112px;
            width: 112px;
        }
        #SpectacleRx input[type="text"].dispense-pd-input {
            min-width: 75px;
            width: 75px;
        }
        .dispense-pd-values {
            align-items: center;
            display: flex;
            gap: 18px;
            justify-content: flex-start;
        }
        .dispense-pd-values strong {
            margin-right: 4px;
        }
        .dispense-treatment-list {
            align-items: start;
            display: grid;
            gap: 8px 32px;
            grid-template-columns: repeat(2, minmax(150px, 1fr));
            justify-content: start;
            margin: 0;
            max-width: 460px;
            text-align: left !important;
            width: max-content;
        }
        .dispense-treatment-list .treat-row {
            align-items: center;
            display: flex;
            gap: 8px;
            justify-content: flex-start;
            margin: 0;
            min-width: 0;
            text-align: left !important;
        }
        /* Centered, bordered Rx panel (screen, browser print, and saved PDF). */
        .rx-prescription-panel {
            width: auto !important;
            max-width: 95%;
            margin: 0 auto !important;
            display: table;
            background: #fff;
            border: 1px solid #cfcfcf;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            padding: 22px 26px;
        }
        .rx-options-block {
            display: inline-block;
            text-align: left !important;
            margin: 0 auto;
        }
        /* Print-only rows are hidden on the interactive screen; shown on print/PDF. */
        .rx-print-only { display: none; }
        .rx-print-only-cell { display: none; }
        /* Screen-only controls stay visible on screen, hidden when printing. */
        .rx-screen-only { display: table-row; }
        /* Screen breathing room: the panel sat tight against its border,
           especially at the top header row and the lens controls at the
           bottom. Print rules override these with !important. */
        #SpectacleRx tr:first-child td, #CTLRx tr:first-child td { padding-top: 6px; }
        #SpectacleRx tr.rx-screen-only td, #CTLRx tr.rx-screen-only td { padding-top: 6px; padding-bottom: 6px; }
        @page { margin: 0.35in; }
        @media print {
            html, body { background: #fff !important; color: #000 !important; font-size: 11px !important; font-family: 'Liberation Sans', Arial, Helvetica, sans-serif !important; }
            .rx-form-wrap, .rx-form-wrap > table { text-align: center !important; width: 100% !important; margin: 14px auto 0 !important; }
            .eye-report-header { width: 5.2in !important; max-width: 96% !important; margin: 14px auto 0 !important; }
            .rx-print-only { display: table-row !important; }
            .rx-print-only td { text-align: center !important; }
            .rx-print-only-cell { display: table-cell !important; }
            #SpectacleRx { table-layout: auto !important; }
            #SpectacleRx tr.rx-colhead td { width: auto !important; }
            .rx-screen-only { display: none !important; }
            #SpectacleRx td.rx-print-hide-col, #CTLRx td.rx-print-hide-col, #SpectacleRx td.rx-pd-cell { display: none !important; }
            #SpectacleRx td.rx-prism-col { display: table-cell !important; }
            #rxPrintPdVal { display: inline-block; border: 1px solid #999999 !important; border-radius: 6px !important; padding: 2px 12px !important; background-color: #ffffff !important; }
            #rxPrintMaterialVal { display: block; text-align: left; }
            #SpectacleRx .rx-type-title { text-align: right !important; text-decoration: none !important; }
            .rx-print-treat-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 18px; text-align: left; }
            .no-print, .btn-print, .btn { display: none !important; }
            .borderShadow, .bordershadow, .rx-prescription-panel {
                box-shadow: none !important;
                border: 1px solid #555 !important;
                background: #fff !important;
                width: 5.2in !important;
                max-width: 96% !important;
                padding: 22px 30px 26px !important;
                border-radius: 14px !important;
                margin: 0 auto !important;
                display: table !important;
            }
            #SpectacleRx hr, #CTLRx hr { display: none !important; }
            input[type="text"], textarea, select {
                border: 1px solid #999999 !important;
                border-radius: 6px !important;
                box-shadow: none !important;
                background-color: #ffffff !important;
                resize: none !important;
                color: #000 !important;
                font-size: 11px !important;
            }
            input[type="radio"], input[type="checkbox"] { color: #000 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .dispense-treatment-list { display: grid !important; text-align: left !important; }
            select { background: #fff !important; color: #000 !important; font-size: 11px !important; }
            table { padding: 2px !important; }
            .refraction td { font-size: 13px !important; padding: 5px 6px !important; }
            #SpectacleRx tr:first-child td, #CTLRx tr:first-child td { font-size: 15pt !important; font-weight: bold; padding-top: 10pt !important; }
            #Spectacle { page-break-inside: avoid; }
            br { line-height: 0.8; }
        }
        .underline {
            text-decoration:underline !important
        }
        #CTLODQUANTITY, #CTLOSQUANTITY {
            width: 300px;
            text-align: left;
            padding-left: 10px !important;
        }
        hr {
            margin:1px;
        }
        label {
            font-size:12px;
        }

        /* specifically include & exclude from printing */
        @media print {
                .no-print {
                    display: none !important;
                }
        }

    </style>
    <!-- jQuery library -->

    <script language="JavaScript">
        <?php require_once($srcdir . "/restoreSession.php"); ?>
        function pick_rxType(rxtype, id) {
            var url = "../../forms/eye_mag/SpectacleRx.php";
            var formData = {
                'RXTYPE': rxtype,
                'id': id,
                'csrf_token_form': <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
            };
            top.restoreSession();
            $.ajax({
                       type: 'POST',
                       url: url,
                       data: formData
                   });
            if (rxtype == 'Trifocal') {
                $("[name$='MIDADD']").show();
                $("[name$='ADD2']").show();
            } else if (rxtype == 'Bifocal') {
                $("[name$='MIDADD']").hide();
                $("[name$='ADD2']").show();
            } else if (rxtype == 'Progressive') {
                $("[name$='MIDADD']").hide();
                $("[name$='ADD2']").show();
            } else if (rxtype == "Single") {
                $("[name$='MIDADD']").hide();
                $("[name$='ADD2']").hide();
            }
        }

        function submit_form() {
            var url = "../../forms/eye_mag/SpectacleRx.php?mode=update";
            formData = $("form#Spectacle").serialize();
            top.restoreSession();
            $.ajax({
                       type: 'POST',
                       url: url,
                       data: formData
                   });
        }

        // Prism base directions act the same as they do on the form: all caps on blur (bi -> BI)
        $("input[name$='PRISM'],input[class^='prism']").on("blur", function() {
            var str = $(this).val();
            str = str.toUpperCase();
            $(this).val(str);
        });

        //add sph and cyl, flip cyl sign, rotate axis 90.
        function reverse_cylinder() {
            var Rsph = $('#ODSPH').val();
            var Rcyl = $('#ODCYL').val();
            var Raxis = $('#ODAXIS').val();
            var Lsph = $('#OSSPH').val();
            var Lcyl = $('#OSCYL').val();
            var Laxis = $('#OSAXIS').val();
            if (Rsph == '' && Rcyl == '' && Lsph == '' && lcyl == '') return;
            if ((!Rcyl.match(/SPH/i)) && (Rcyl > '')) {
                if (Rsph.match(/plano/i)) Rsph = '0';
                Rsph = Number(Rsph);
                Rcyl = Number(Rcyl);
                Rnewsph = Rsph + Rcyl;
                if (Rnewsph == 0) Rnewsph = "PLANO";
                Rnewcyl = Rcyl * -1;
                if (Rnewcyl > 0) Rnewcyl = "+" + Rnewcyl;
                if (parseInt(Raxis) < 90) {
                    Rnewaxis = parseInt(Raxis) + 90;
                } else {
                    Rnewaxis = parseInt(Raxis) - 90;
                }
                if (Rnewcyl == '0') Rnewcyl = "SPH";
                if (Rnewsph == '0') {
                    Rnewsph = "PLANO";
                    if (Rnewcyl == "SPH") Rnewcyl = '';
                }
                $("#ODSPH").val(Rnewsph);
                $("#ODCYL").val(Rnewcyl);
                $("#ODAXIS").val(Rnewaxis);
                $('#ODAXIS').trigger('blur');
                $('#ODSPH').trigger('blur');
                $('#ODCYL').trigger('blur');
            }
            if ((!Lcyl.match(/SPH/i)) && (Lcyl > '')) {
                if (!Lsph.match(/\d/)) Lsph = '0';
                Lsph = Number(Lsph);
                Lcyl = Number(Lcyl);
                Lnewsph = Lsph + Lcyl;
                Lnewcyl = Lcyl * -1;
                if (Lnewcyl > 0) Lnewcyl = "+" + Lnewcyl;
                if (parseInt(Laxis) < 90) {
                    Lnewaxis = parseInt(Laxis) + 90;
                } else {
                    Lnewaxis = parseInt(Laxis) - 90;
                }

                if (Lnewcyl == '0') Lnewcyl = "SPH";
                if (Lnewsph == '0') {
                    Lnewsph = "PLANO";
                    if (Lnewcyl == "SPH") Lnewcyl = '';
                }

                $("#OSSPH").val(Lnewsph);
                $("#OSCYL").val(Lnewcyl);
                $("#OSAXIS").val(Lnewaxis);
                $('#OSAXIS').trigger('blur');
                $('#OSSPH').trigger('blur');
                $('#OSCYL').trigger('blur');
            }
        }
        $(function () {
            var win = null;
            try {
                if (typeof top !== 'undefined' && top && typeof top.printLogSetup === 'function') {
                    win = top;
                } else if (typeof opener !== 'undefined' && opener && opener.top && typeof opener.top.printLogSetup === 'function') {
                    win = opener.top;
                }
            } catch (e) { win = null; }
            var printButton = document.getElementById('printbutton');
            var rxPdfTitle = (function () {
                var d = new Date();
                function pad(n) { return String(n).padStart(2, '0'); }
                var ptName = <?php echo js_escape(Preg::replace('/[^A-Za-z0-9_-]+/', '_', trim(EyeFormData::text($pat_data['fname'] ?? '') . '_' . EyeFormData::text($pat_data['lname'] ?? '')))); ?>;
                var ptId = <?php echo js_escape(Preg::replace('/[^A-Za-z0-9_-]+/', '_', EyeFormData::text($pat_data['pubpid'] ?? $pid))); ?>;
                var ref = <?php echo js_escape(Preg::replace('/[^A-Za-z0-9_-]+/', '_', EyeFormData::text($REFTYPE))); ?>;
                var base = 'Glasses_Rx_' + (ptName ? ptName + '_' : '') + ptId + '_' + d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + '_' + ref;
                return base;
            })();
            var rxRefType = <?php echo js_escape(EyeFormData::text($REFTYPE)); ?>;
            var rxNumber = <?php echo js_escape(EyeFormData::text(CurrentRequest::get()->request->get('rx_number', CurrentRequest::get()->query->get('rx_number')) ?? '')); ?>;
            var rxPrintedNotified = false;
            function notifyPrintedToEyeForm() {
                var info = { refType: rxRefType, rx: rxNumber };
                var targets = [];
                [window.parent, top, (window.opener && window.opener.top) || null].forEach(function (w) {
                    if (w && targets.indexOf(w) === -1) { targets.push(w); }
                });
                targets.forEach(function (w) {
                    try {
                        if (typeof w.eyeMagShowPrintedNote === 'function') { w.eyeMagShowPrintedNote(info); }
                    } catch (e) {}
                });
                rxPrintedNotified = true;
            }
            window.addEventListener('pagehide', function () {
                if (rxPrintedNotified) { notifyPrintedToEyeForm(); }
            });
            var originalTitle = document.title;
            var topTitle = null;
            try { topTitle = top.document.title; } catch (e) {}
            var setRxPrintTitle = function () {
                document.title = rxPdfTitle;
                try { top.document.title = rxPdfTitle; } catch (e) {}
            };
            var printPending = false;
            var printAfterFired = false;
            var printMediaDownFirst = false;
            var printSeq = [];
            var rxPrintLog = function (ev) {
                printSeq.push(ev);
                try { console.info('[RxPrint]', printSeq.join(' -> ')); } catch (e) {}
            };
            window.addEventListener('focus', function () {
                if (printPending && !printAfterFired) { rxPrintLog('focus-before-afterprint'); }
            });
            try {
                window.matchMedia('print').addEventListener('change', function (e) {
                    if (!e.matches && printPending && !printAfterFired) {
                        printMediaDownFirst = true;
                        rxPrintLog('media-down-before-afterprint');
                    } else if (e.matches && printPending) {
                        rxPrintLog('media-up');
                    }
                });
            } catch (e) {}
            var rxPdfSaveFailed = false;
            var restoreRxPrintTitle = function () {
                document.title = originalTitle;
                try { if (topTitle !== null) top.document.title = topTitle; } catch (e) {}
                var wasPending = printPending;
                printPending = false;
                printAfterFired = true;
                rxPrintLog('afterprint');
                if (!wasPending) { return; }
                // Browsers fire afterprint for BOTH Print and Cancel, with no
                // direct signal which happened. In Chrome, cancelling reverts
                // the print media query BEFORE afterprint; a completed print
                // fires afterprint first. (Focus returns in both cases, so it
                // is logged for diagnosis but not used as the cancel signal,
                // and document.hasFocus() must not gate closing either: it is
                // true again by decision time on either path in Chrome.)
                setTimeout(function () {
                    var cancelled = printMediaDownFirst;
                    printMediaDownFirst = false;
                    rxPrintLog(cancelled ? 'decision=cancel' : 'decision=printed');
                    if (rxPdfSaveFailed) {
                        rxPdfSaveFailed = false;
                        alert(<?php echo xlj('The prescription PDF could not be saved to Documents. Your printed copy is unaffected.'); ?>);
                    }
                    if (cancelled) { return; }
                    notifyPrintedToEyeForm();
                    try {
                        if (window.opener && !window.opener.closed) { window.close(); return; }
                    } catch (e) {}
                    try { if (typeof dlgclose === 'function') { dlgclose(); } } catch (e) {}
                }, 400);
            };
            window.addEventListener('beforeprint', function () {
                printPending = true;
                printAfterFired = false;
                printMediaDownFirst = false;
                printSeq = [];
                rxPrintLog('beforeprint');
                setRxPrintTitle();
            });
            window.addEventListener('afterprint', restoreRxPrintTitle);
            var nativePrint = window.print.bind(window);
            window.print = function () {
                setRxPrintTitle();
                return nativePrint();
            };
            // Keep the print-only Lens Material/Treatments rows in sync with the
            // live selections. The rows are rendered server-side from saved values,
            // which are usually blank; without this sync, choosing a material or
            // treatment in the dialog would never reach the printed Rx (the
            // editable rows are hidden by the print CSS).
            var updateRxPrintRows = function () {
                var syncRow = function (rowId, valId, value) {
                    var row = document.getElementById(rowId);
                    var val = document.getElementById(valId);
                    if (!row || !val) { return; }
                    value = String(value || '').trim();
                    val.textContent = value;
                    if (value) {
                        row.style.removeProperty('display');
                    } else {
                        row.style.setProperty('display', 'none', 'important');
                    }
                };
                var matSel = document.querySelector('select[name="LENS_MATERIAL"]');
                var matText = '';
                if (matSel && matSel.selectedIndex >= 0 && matSel.options[matSel.selectedIndex]) {
                    matText = matSel.options[matSel.selectedIndex].text;
                }
                syncRow('rxPrintMaterialRow', 'rxPrintMaterialVal', matText);
                var treatTitles = [];
                document.querySelectorAll('input[name^="LENS_TREATMENTS_"]:checked').forEach(function (box) {
                    var label = document.querySelector('label[for="' + box.id + '"]');
                    var title = label ? label.textContent.trim() : String(box.value || '').trim();
                    if (title) { treatTitles.push(title); }
                });
                var treatGrid = document.getElementById('rxPrintTreatmentsVal');
                if (treatGrid) {
                    while (treatGrid.firstChild) { treatGrid.removeChild(treatGrid.firstChild); }
                    treatTitles.forEach(function (title) {
                        var item = document.createElement('span');
                        item.textContent = title;
                        treatGrid.appendChild(item);
                    });
                }
                var treatRow = document.getElementById('rxPrintTreatmentsRow');
                if (treatRow) {
                    if (treatTitles.length) {
                        treatRow.style.removeProperty('display');
                    } else {
                        treatRow.style.setProperty('display', 'none', 'important');
                    }
                }
                var pdInput = document.getElementById('BPDD');
                if (pdInput) { syncRow('rxPrintPdRow', 'rxPrintPdVal', pdInput.value); }
            };
            $('#Spectacle').on('change', 'select[name="LENS_MATERIAL"], input[name^="LENS_TREATMENTS_"], input[name="ODPRISM"], input[name="OSPRISM"]', updateRxPrintRows);
            updateRxPrintRows();
            if (win && printButton) {
                // Pass the title as logdata so print logging stays enabled (and
                // the button is not hidden) when gbl_print_log_option hides
                // buttons that have no logdata. printLogSetup also wires
                // btn.onclick -> printLogPrint -> window.print(); clear that
                // handler because the click listener below prints explicitly
                // via printLogPrint. Leaving both in place opened the print
                // dialogue twice per click.
                win.printLogSetup(printButton, rxPdfTitle);
                printButton.onclick = null;
            }
            if (printButton) printButton.addEventListener('click', function (event) {
                var pd = document.getElementById('BPDD');
                if (pd && !String(pd.value || '').trim()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    alert(<?php echo xlj('Binocular PD is required before printing this prescription.'); ?>);
                    pd.focus();
                    return;
                }
                document.title = rxPdfTitle;
                updateRxPrintRows();
                // Save the PDF to Documents in the background (independent of
                // whether the patient is dispensed). Dispatched first so it runs
                // while the user is in the print dialogue; do not block the print.
                if (typeof top.restoreSession === 'function') top.restoreSession();
                var form = document.getElementById('Spectacle');
                var formData = new FormData(form);
                formData.append('save_pdf', '1');
                formData.append('pid', <?php echo js_escape(EyeFormData::text($pid)); ?>);
                formData.append('encounter', <?php echo js_escape(EyeFormData::text($encounter)); ?>);
                fetch(window.location.href, {method: 'POST', body: formData, credentials: 'same-origin'})
                    .then(function (response) { return response.json(); })
                    .then(function (result) {
                        if (!result || result.success !== true) { rxPdfSaveFailed = true; }
                    })
                    .catch(function (error) {
                        rxPdfSaveFailed = true;
                        console.warn('PDF save to Documents failed:', error.message || error);
                    });
                // Print this same modal page so the print dialogue opens
                // immediately. The @media print CSS hides controls and shows
                // static Lens Material / Lens Treatments rows on the paper Rx.
                // Go through printLogPrint (print + optional print logging)
                // exactly once; fall back to window.print() when the print-log
                // helper is unavailable in the host window.
                event.preventDefault();
                event.stopImmediatePropagation();
                window.focus();
                if (win && typeof win.printLogPrint === 'function') {
                    win.printLogPrint(printButton);
                } else {
                    window.print();
                }
            }, true);

            var savePdfButton = document.getElementById('savePdfButton');
            if (savePdfButton) {
                savePdfButton.addEventListener('click', function (event) {
                    event.preventDefault();
                    if (typeof top.restoreSession === 'function') top.restoreSession();
                    var formData = new FormData(document.getElementById('Spectacle'));
                    formData.append('save_pdf', '1');
                    formData.append('pid', <?php echo js_escape(EyeFormData::text($pid)); ?>);
                    formData.append('encounter', <?php echo js_escape(EyeFormData::text($encounter)); ?>);
                    fetch(window.location.href, {method: 'POST', body: formData})
                        .then(function (response) { return response.json(); })
                        .then(function (result) {
                            if (!result.success) throw new Error(result.error || <?php echo xlj('Save failed.'); ?>);
                            alert(result.message || <?php echo xlj('Saved.'); ?>);
                        })
                        .catch(function (error) { alert(error.message || <?php echo xlj('Save failed.'); ?>); });
                });
            }
            // Dispense field-state tracking: mark fields the user edits so the
            // "changed" (light blue) style applies. Matches the eye form's
            // focus/change color pattern.
            $('#SpectacleRx').on('change', 'input[type="text"], textarea, select', function () {
                $(this).attr('data-changed', '1');
            });
        });
    </script>
    <script>
        /** Open the signature or practice-logo editor and refresh the prescription after it closes. */
        function openEyeAssetEditor(asset, providerId) {
            const params = new URLSearchParams({asset: asset});
            if (providerId) params.set('provider_id', String(providerId));
            const url = <?php echo js_escape(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/eye_mag/asset_manager.php'); ?> + '?' + params.toString();
            top.restoreSession();
            // Snapshot the prescription fields first: the render_only refresh
            // below reloads the page, and edits made since the last autosave
            // would otherwise be discarded. The snapshot is reapplied on load.
            var snapshot = {};
            $('#Spectacle').find('input, select, textarea').each(function () {
                if (!this.name) { return; }
                if (this.type === 'checkbox' || this.type === 'radio') {
                    if (this.checked) { snapshot[this.name + '::' + this.value] = true; }
                } else {
                    snapshot[this.name] = $(this).val();
                }
            });
            try { sessionStorage.setItem('eyeMagRxAssetSnapshot', JSON.stringify(snapshot)); } catch (e) {}
            const editor = dlgopen(
                url,
                asset === 'signature' ? 'eye_signature' : 'eye_practice_logo',
                asset === 'signature' ? 780 : 720,
                asset === 'signature' ? 720 : 470,
                '',
                asset === 'signature' ? <?php echo xlj('My Signature'); ?> : <?php echo xlj('Practice Logo'); ?>,
                // dlgopen resolves its promise on 'init' by default; wait for
                // the editor to actually close before refreshing.
                {resolvePromiseOn: 'close'}
            );
            if (editor && typeof editor.then === 'function') {
                editor.then(function () {
                    var refreshUrl = new URL(window.location.href);
                    refreshUrl.searchParams.set('render_only', '1');
                    var existingId = document.getElementById('id');
                    if (existingId && existingId.value) refreshUrl.searchParams.set('id', existingId.value);
                    window.location.replace(refreshUrl.toString());
                });
            }
        }
    </script>
</head>
<body>
<?php
    // The saved PDF is rendered from this same HTML. Use the file-backed,
    // physically sized header on the print pass: a data-URI logo would inline
    // the full image into mPDF's input and can exceed pcre.backtrack_limit.
    echo report_header(EyeFormData::text($pid), $isPdfRequest ? 'PDF' : 'web', $canEditLogo);
?>
<div style="height:4px;" class="no-print"></div>
<?php
if ($refType?->isContactLens()) {
    $expir = date("Y-m-d", strtotime($CTL_expir, strtotime(EyeFormData::text($data['date']))));
} else {
    $expir = date("Y-m-d", strtotime($RX_expir, strtotime(EyeFormData::text($data['date']))));
}
    $expir_date = oeFormatShortDate($expir);
?>
<div style="text-align:center;">
<p style="text-align:center;font-size:16px;margin-top:50px;"><span class="font-weight-bold"><?php echo xlt('Expiration Date'); ?>: </span>
    &nbsp;&nbsp;     <?php echo text($expir_date); ?>
</p>

<form method="post" action="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/forms/<?php echo text($form_folder); ?>/SpectacleRx.php?mode=update"
      id="Spectacle" class="eye_mag pure-form text-center" name="Spectacle">
    <!-- start container for the main body of the form -->
    <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>">
    <input type="hidden" name="REFDATE" id="REFDATE" value="<?php echo attr($data['date']); ?>">
    <input type="hidden" name="RXTYPE" id="RXTYPE" value="<?php echo attr($RXTYPE); ?>">
    <input type="hidden" name="REFTYPE" value="<?php echo attr($REFTYPE); ?>"/>
    <input type="hidden" name="pid" id="pid" value="<?php echo attr(EyeFormData::text($pid)); ?>">
    <input type="hidden" name="id" id="id" value="<?php echo attr($insert_this_id); ?>">
    <input type="hidden" name="encounter" id="encounter" value="<?php echo attr($encounter); ?>">

    <div class="rx-form-wrap">
        <table class="mx-auto">
            <tr>
                <td>
                    <?php
                    if (!$refType?->isContactLens()) {
                        // Prefer the combined prism fields and retain the legacy
                        // components as a fallback for older prescriptions.
                        $odPrismTxt = $dispensePrismText($ODPRISM ?? '', $ODHPD, $ODHBASE, $ODVPD, $ODVBASE);
                        $osPrismTxt = $dispensePrismText($OSPRISM ?? '', $OSHPD, $OSHBASE, $OSVPD, $OSVBASE);
                        $hasPrism = $odPrismTxt !== '' || $osPrismTxt !== '';
                        $spectacleCols = 7;
                        $nearSpacerCols = $hasPrism ? 2 : 1;
                        ?>
                                                        <table id="SpectacleRx" name="SpectacleRx" class="refraction bordershadow rx-prescription-panel rx-cols-7"
                                   style="top:0px;margin:0 auto;">
                                <tr class="font-weight-bold text-center rx-colhead">
                                    <td class="rx-print-only-cell"></td>
                                    <td><i name="reverse" id="reverse" class="fa fa-gamepad fa-2x no-print"></i></td>
                                    <td><?php echo xlt('Sph{{Sphere}}'); ?></td>
                                    <td><?php echo xlt('Cyl{{Cylinder}}'); ?></td>
                                    <td><?php echo xlt('Axis{{Axis of a glasses prescription}}'); ?></td>
                                    <td class="rx-print-hide-col"><?php echo xlt('Acuity'); ?></td>
                                    <td class="rx-prism-col"><?php echo xlt('Prism'); ?></td>
                                    <td rowspan="5" class="text-right align-middle font-weight-bold rx-type-cell" colspan="1" >
                                        <span class="rx-type-title"><?php echo xlt('Rx Type'); ?></span>
                                        <br/><br/>
                                        <?php if ($isPdfRequest) { ?>
                                            <?php echo text($rxTypeLabel); ?>
                                        <?php } else { ?>
                                        <span id="SingleVision_span" name="SingleVision_span">
                                            <label for="RXTYPE_Single"><?php echo xlt('Single'); ?></label>
                                            <input type="radio"
                                                   onclick="pick_rxType('Single',<?php echo attr_js($insert_this_id); ?>); $('#RXTYPE').val('Single');"
                                                   value="Single" id="RXTYPE_Single" name="RXTYPE"
                                                   <?php echo attr($Single); ?> />
                                        </span>
                                        <br/>
                                        <span id="Bifocal_span" name="Bifocal_span">
                                            <label for="RXTYPE_Bifocal"><?php echo xlt('Bifocal'); ?></label>
                                            <input type="radio"
                                                   onclick="pick_rxType('Bifocal',<?php echo attr_js($insert_this_id); ?>); $('#RXTYPE').val('Bifocal');"
                                                   value="Bifocal" id="RXTYPE_Bifocal" name="RXTYPE" <?php echo attr($Bifocal); ?> />
                                        </span>
                                        <br/>
                                        <span id="Trifocal_span" name="Trifocal_span">
                                            <label for="RXTYPE_Trifocal"><?php echo xlt('Trifocal'); ?></label>
                                            <input type="radio"
                                                   onclick="pick_rxType('Trifocal',<?php echo attr_js($insert_this_id); ?>); $('#RXTYPE').val('Trifocal');"
                                                   value="Trifocal" id="RXTYPE_Trifocal"
                                                   name="RXTYPE" <?php echo attr($Trifocal); ?>>
                                        </span>
                                        <br/>
                                        <span id="Progressive_span">
                                            <label for="RXTYPE_Progressive">
                                                <?php echo xlt('Prog.{{Progressive lenses}}'); ?>
                                            </label>
                                            <input type="radio"
                                                   onclick="pick_rxType('Progressive',<?php echo attr_js($insert_this_id); ?>); $('#RXTYPE').val('Progressive');"
                                                   value="Progressive" id="RXTYPE_Progressive"
                                                   name="RXTYPE" <?php echo attr($Progressive); ?>>
                                        </span>
                                        <br/>
                                        <?php } ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td rowspan="2" class="rx-print-only-cell text-right font-weight-bold">Distance:</td>
                                    <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                                    <td><input type="text" id="ODSPH" name="ODSPH" value="<?php echo attr($ODSPH); ?>"></td>
                                    <td><input type="text" id="ODCYL" name="ODCYL" value="<?php echo attr($ODCYL); ?>"></td>
                                    <td><input type="text" id="ODAXIS" name="ODAXIS" value="<?php echo attr($ODAXIS); ?>"></td>
                                    <td class="rx-print-hide-col"><input type="text" id="ODVA" name="ODVA" value="<?php echo attr(EyeFormData::text($ODVA)); ?>"></td>
                                    <td class="rx-prism-col">
                                        <input type="text" class="prism dispense-prism-input" id="ODPRISM" name="ODPRISM"
                                               value="<?php echo attr($odPrismTxt); ?>">
                                        <input type="hidden" id="ODHPD" name="ODHPD" value="<?php echo attr($ODHPD); ?>">
                                        <input type="hidden" id="ODHBASE" name="ODHBASE" value="<?php echo attr($ODHBASE); ?>">
                                        <input type="hidden" id="ODVPD" name="ODVPD" value="<?php echo attr($ODVPD); ?>">
                                        <input type="hidden" id="ODVBASE" name="ODVBASE" value="<?php echo attr($ODVBASE); ?>">
                                    </td>
                                </tr>
                                <tr>
                                    <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                                    <td><input type="text" id="OSSPH" name="OSSPH" value="<?php echo attr($OSSPH); ?>"></td>
                                    <td><input type="text" id="OSCYL" name="OSCYL" value="<?php echo attr($OSCYL); ?>"></td>
                                    <td><input type="text" id="OSAXIS" name="OSAXIS" value="<?php echo attr($OSAXIS); ?>"></td>
                                    <td class="rx-print-hide-col"><input type="text" id="OSVA" name="OSVA" value="<?php echo attr(EyeFormData::text($OSVA)); ?>"></td>
                                    <td class="rx-prism-col">
                                        <input type="text" class="prism dispense-prism-input" id="OSPRISM" name="OSPRISM"
                                               value="<?php echo attr($osPrismTxt); ?>">
                                        <input type="hidden" id="OSHPD" name="OSHPD" value="<?php echo attr($OSHPD); ?>">
                                        <input type="hidden" id="OSHBASE" name="OSHBASE" value="<?php echo attr($OSHBASE); ?>">
                                        <input type="hidden" id="OSVBASE" name="OSVBASE" value="<?php echo attr($OSVBASE); ?>">
                                        <input type="hidden" id="OSVPD" name="OSVPD" value="<?php echo attr($OSVPD); ?>">
                                    </td>
                                </tr>
                                <tr>
                                    <td rowspan="2" class="rx-print-only-cell text-right font-weight-bold"><?php echo xlt('ADD'); ?>:<br/><?php echo xlt("Mid{{Middle segment in a trifocal glasses prescription}}"); ?> /<?php echo xlt('Near'); ?></td>
                                    <td><b><?php echo xlt('OD{{right eye}}'); ?>:</b></td>
                                    <td><input type="text" id="ODMIDADD" name="ODMIDADD"
                                                              value="<?php echo attr(EyeFormData::text($ODMIDADD)); ?>"></td>
                                    <td><input type="text" id="ODADD2" name="ODADD2"
                                                              value="<?php echo attr($ODADD2); ?>"></td>
                                    <td></td>
                                    <td class="rx-print-hide-col"></td>
                                    <td class="rx-pd-cell" style="text-align:center;">
                                        <span class="font-weight-bold"><?php echo xlt('PD'); ?></span><br/>
                                        <input type="text" class="dispense-pd-input" id="BPDD" name="BPDD" required
                                               value="<?php echo attr($BPDD); ?>" onchange="submit_form();">
                                        <?php if ($pdHighestRecorded) { ?>
                                            <br/><span style="color:red;font-size:0.85em;">* <?php echo xlt('highest recorded'); ?></span>
                                        <?php } ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td><b><?php echo xlt('OS{{left eye}}'); ?>:</b></td>
                                    <td><input type="text" id="OSMIDADD" name="OSMIDADD" value="<?php echo attr(EyeFormData::text($OSMIDADD)); ?>"></td>
                                    <td><input type="text" id="OSADD2" name="OSADD2" value="<?php echo attr($OSADD2); ?>"></td>
                                    <td></td>
                                    <td class="rx-print-hide-col"></td>
                                    <td class="rx-print-hide-col"></td>
                                </tr>
                                <?php if ($isPdfRequest) { ?>
                                <tr>
                                    <td colspan="2" class="text-right font-weight-bold">Binocular PD:</td>
                                    <td><span class="rx-pdf-field"><?php echo text($BPDD); ?></span></td>
                                    <td colspan="2"></td>
                                </tr>
                                <?php } else { ?>
                                <tr class="rx-print-only" id="rxPrintPdRow">
                                    <td colspan="2" class="text-right font-weight-bold">Binocular PD:</td>
                                    <td style="text-align:center;"><span id="rxPrintPdVal"><?php echo text($BPDD); ?></span></td>
                                    <td colspan="4"></td>
                                </tr>
                                <?php } ?>
                                <?php if (($orAxisChangeOD ?? false) || ($orAxisChangeOS ?? false)) { ?>
                                <tr class="no-print">
                                    <td colspan="7" style="color:red;font-weight:bold;">
                                        <span style="color:red;font-weight:bold;">*</span> <?php echo xlt('Values recalculated based on cylinder/axis changes. Confirm before printing.'); ?>
                                    </td>
                                </tr>
                                <?php } ?>
                                <tr>
                                    <td colspan="2" class="text-right font-weight-bold" style="vertical-align:top;"><?php echo xlt('Comments'); ?>:</td>
                                    <td colspan="5">
                                    <?php // Editable before printing. Posted as COMMENTS, the form_eye_mag_dispense
                                    // column, so the dispensed record keeps what was actually printed. ?>
                                    <textarea class="w-100" style="height:3em;" id="CRCOMMENTS"
                                              name="COMMENTS" onchange="submit_form();"><?php echo text($COMMENTS); ?></textarea>
                                    </td>
                                </tr>
                                <?php
                                // Lens material/treatments sit below the core Rx grid, aligned
                                // into the same columns (label columns + field starting at Sph).
                                $matPrint = trim(EyeFormData::text($LENS_MATERIAL)) !== '';
                                $treatPrint = false;
                                $treatTitles = [];
                                foreach (explode('|', EyeFormData::text($LENS_TREATMENTS)) as $treatOne) {
                                    $treatOne = trim($treatOne);
                                    if ($treatOne === '') {
                                        continue;
                                    }
                                    $treatPrint = true;
                                    $treatTitle = EyeFormData::text(getListItemTitle('Eye_Lens_Treatments', $treatOne));
                                    $treatTitles[] = $treatTitle !== '' ? $treatTitle : $treatOne;
                                }
                                $matTitle = EyeFormData::text(getListItemTitle('Eye_Lens_Material', EyeFormData::text($LENS_MATERIAL)));
                                if ($matTitle === '') {
                                    $matTitle = EyeFormData::text($LENS_MATERIAL);
                                }
                                ?>
                                <?php if ($isPdfRequest) { ?>
                                <!-- PDF save: static rows only (no editable controls) -->
                                    <?php if ($matPrint) { ?>
                                <tr>
                                    <td colspan="2" class="text-right font-weight-bold">Lens Type:</td>
                                    <td colspan="5"><span class="rx-pdf-field rx-pdf-field-left"><?php echo text($matTitle); ?></span></td>
                                </tr>
                                    <?php } ?>
                                    <?php if ($treatPrint) { ?>
                                        <?php $treatPairs = array_chunk($treatTitles, 2); ?>
                                        <?php foreach ($treatPairs as $pairIdx => $pair) { ?>
                                <tr>
                                            <?php if ($pairIdx === 0) {
                                                ?><td colspan="2" rowspan="<?php echo count($treatPairs); ?>" class="text-right font-weight-bold" style="vertical-align:top;">Lens Treatments:</td><?php
                                            } ?>
                                    <td><?php echo text($pair[0]); ?></td>
                                    <td colspan="2"><?php echo isset($pair[1]) ? text($pair[1]) : ''; ?></td>
                                </tr>
                                        <?php } ?>
                                    <?php } ?>
                                <?php } else { ?>
                                <!-- Screen / browser print: static rows (shown on print via CSS) + editable rows.
                                     Always rendered: most wearing records have no lens material/treatments
                                     saved yet, and the provider picks them in this dialog. The print
                                     handler syncs these rows from the live selections before printing
                                     and hides empty ones (see updateRxPrintRows below). -->
                                <tr class="rx-print-only" id="rxPrintMaterialRow">
                                    <td colspan="2" class="text-right font-weight-bold">Lens Type:</td>
                                    <td colspan="5" style="text-align:left;"><span id="rxPrintMaterialVal"><?php echo text($matTitle); ?></span></td>
                                </tr>
                                <!-- Screen-only editable Lens Type row, aligned into the grid
                                     (label in the label columns, control starting at the Sph column) -->
                                <tr class="dispense_data rx-screen-only">
                                    <td colspan="2" class="text-right font-weight-bold" style="vertical-align:middle;"><?php echo xlt('Lens Type'); ?>:</td>
                                    <td colspan="5" style="text-align:left;">
                                        <div class="rx-options-block"><?php
                                        echo generate_select_list("LENS_MATERIAL", "Eye_Lens_Material", "$LENS_MATERIAL", '', ' ', '', 'restoreSession;submit_form();', '', ['style' => 'width:150px;height:25px;']);
                                        ?></div>
                                    </td>
                                </tr>
                                <tr class="rx-print-only" id="rxPrintTreatmentsRow">
                                    <td colspan="2" class="text-right font-weight-bold" style="vertical-align:top;">Lens Treatments:</td>
                                    <td colspan="5"><div class="rx-print-treat-grid" id="rxPrintTreatmentsVal"></div></td>
                                </tr>
                                <!-- Screen-only editable Lens Treatments row, aligned into the grid
                                     (label in the label columns, checkboxes starting at the Sph column) -->
                                <tr class="rx-screen-only">
                                    <td colspan="2" class="text-right font-weight-bold" style="vertical-align:top;"><?php echo xlt('Lens Treatments'); ?>:</td>
                                    <td colspan="5" class="bold">
                                        <div class="dispense-treatment-list">
                                        <input type="hidden" name="LENS_TREATMENTS" value="">
                                        <?php echo generate_lens_treatments($W ?? '', $LENS_TREATMENTS); ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php } ?>
                                <?php
                                // Ancillary lab values (slab off / vertex distance) ride along
                                // below the lens rows when present; no collapse header line.
                                $showLabValues = trim(EyeFormData::text($ODSLABOFF) . EyeFormData::text($OSSLABOFF) . EyeFormData::text($ODVERTEXDIST) . EyeFormData::text($OSVERTEXDIST)) !== '';
                                if ($showLabValues) { ?>
                                <tr class="dispense_data" style="font-weight:bold;text-align:center;">
                                    <td colspan="2"></td>
                                    <td colspan="2"><?php echo xlt('Slab Off'); ?></td>
                                    <td colspan="3"><?php echo xlt('Vert Distance{{abbreviation for Vertex Distance}}'); ?></td>
                                </tr>
                                <tr class="dispense_data">
                                    <td colspan="2" class="font-weight-bold text-right"><?php echo xlt('OD{{right eye}}'); ?></td>
                                    <td colspan="2"><input type="text" class="prism" id="ODSLABOFF" name="ODSLABOFF" value="<?php echo attr($ODSLABOFF); ?>"></td>
                                    <td colspan="3"><input type="text" class="prism" id="ODVERTEXDIST" name="ODVERTEXDIST" value="<?php echo attr($ODVERTEXDIST); ?>"></td>
                                </tr>
                                <tr class="dispense_data">
                                    <td colspan="2" class="font-weight-bold text-right"><?php echo xlt('OS{{left eye}}'); ?></td>
                                    <td colspan="2"><input type="text" class="prism" id="OSSLABOFF" name="OSSLABOFF" value="<?php echo attr($OSSLABOFF); ?>"></td>
                                    <td colspan="3"><input type="text" class="prism" id="OSVERTEXDIST" name="OSVERTEXDIST" value="<?php echo attr($OSVERTEXDIST); ?>"></td>
                                </tr>
                                <?php } ?>
                            </table>
                            &nbsp;<br/><br/><br/>
                            <?php
                    } else {
                        $adds = (bool) ($ODADD ?? null) || (bool) ($OSADD ?? null) ? 1 : '';
                        ?>
                            <table id="CTLRx" name="CTLRx" class="refraction bordershadow rx-prescription-panel" style="margin:0 auto;">
                                <tr class="bold center">
                                    <td class="right bold underline"><?php echo xlt('Right Lens'); ?></td>
                                </tr>
                                <tr>
                                    <td colspan="2" class="right bold text-uppercase"><?php echo xlt('Brand'); ?>:</td>
                                    <td colspan="4" class="left"><?php echo text(getListItemTitle('CTLBrand', $CTLBRANDOD) ?: $CTLBRANDOD); ?><?php
                                        $ctlManufacturerOdTitle = getListItemTitle('CTLManufacturer', $CTLMANUFACTUREROD) ?: $CTLMANUFACTUREROD;
                                    if ($ctlManufacturerOdTitle !== '') {
                                        echo " (" . text($ctlManufacturerOdTitle) . ")";
                                    } ?></td>
                                </tr>
                                <tr class="bold">
                                    <td><?php echo xlt('SPH{{Sphere}}'); ?></td>
                                    <td><?php echo xlt('CYL{{Cylinder}}'); ?></td>
                                    <td><?php echo xlt('AXIS{{Axis of a glasses prescription}}'); ?></td>
                                    <td><?php echo xlt('BC{{Base Curve}}'); ?></td>
                                    <td><?php echo xlt('DIAM{{Diameter}}'); ?></td>
                                <?php
                                if ($adds) {
                                    ?>
                                            <td><?php echo xlt('ADD{{Bifocal Add}}'); ?></td>
                                <?php } ?>
                                </tr>
                                <tr>
                                    <td><input type=text id="CTLODSPH" name="CTLODSPH" value="<?php echo attr($ODSPH); ?>">
                                    </td>
                                    <td><input type=text id="CTLODCYL" name="CTLODCYL" value="<?php echo attr($ODCYL); ?>">
                                    </td>
                                    <td><input type=text id="CTLODAXIS" name="CTLODAXIS"
                                               value="<?php echo attr($ODAXIS); ?>"></td>
                                    <td><input type=text id="CTLODBC" name="CTLODBC" value="<?php echo attr($ODBC); ?>">
                                    </td>
                                    <td><input type=text id="CTLODDIAM" name="CTLODDIAM"
                                               value="<?php echo attr($ODDIAM); ?>"></td>
                                    <?php
                                    if ($adds) {
                                        ?>
                                            <td><input type=text id="CTLODADD" name="CTLODADD" value="<?php echo attr($ODADD); ?>">
                                            </td>
                                    <?php } ?>
                                </tr>
                                <tr>
                                    <td colspan="2" class="right bold text-uppercase"><?php echo xlt('Quantity:'); ?></td>
                                    <td colspan="4" class="left"><input id="CTLODQUANTITY" name="CTLODQUANTITY" value="<?php echo attr($CTLODQUANTITY); ?>" type="text" class="left" /></td>
                                </tr>
                                <tr>
                                    <td class="right bold large underline"><?php echo xlt('Left Lens'); ?></td>
                                </tr>
                                <tr>
                                    <td colspan="2" class="right bold text-uppercase"><?php echo xlt('Brand'); ?>:</td>
                                    <td colspan="4" class="left"><?php echo text(getListItemTitle('CTLBrand', $CTLBRANDOS) ?: $CTLBRANDOS); ?><?php
                                        $ctlManufacturerOsTitle = getListItemTitle('CTLManufacturer', $CTLMANUFACTUREROS) ?: $CTLMANUFACTUREROS;
                                    if ($ctlManufacturerOsTitle !== '') {
                                        echo " (" . text($ctlManufacturerOsTitle) . ")";
                                    } ?></td>
                                </tr>
                                <tr class="bold" style="line-height:0.3em;font-size:0.6em;">
                                    <td><?php echo xlt('SPH{{Sphere}}'); ?></td>
                                    <td><?php echo xlt('CYL{{Cylinder}}'); ?></td>
                                    <td><?php echo xlt('AXIS{{Axis of a glasses prescription}}'); ?></td>
                                    <td><?php echo xlt('BC{{Base Curve}}'); ?></td>
                                    <td><?php echo xlt('DIAM{{Diameter}}'); ?></td>
                                    <?php
                                    if ($adds) {
                                        ?>
                                            <td><?php echo xlt('ADD{{Bifocal Add}}'); ?></td>
                                    <?php } ?>
                                </tr>
                                <tr>
                                    <td><input type=text id="CTLOSSPH" name="CTLOSSPH" value="<?php echo attr($OSSPH); ?>">
                                    </td>
                                    <td><input type=text id="CTLOSCYL" name="CTLOSCYL" value="<?php echo attr($OSCYL); ?>">
                                    </td>
                                    <td><input type=text id="CTLOSAXIS" name="CTLOSAXIS"
                                               value="<?php echo attr($OSAXIS); ?>"></td>
                                    <td><input type=text id="CTLOSBC" name="CTLOSBC" value="<?php echo attr($OSBC); ?>">
                                    </td>
                                    <td><input type=text id="CTLOSDIAM" name="CTLOSDIAM"
                                               value="<?php echo attr($OSDIAM); ?>"></td>
                                    <?php
                                    if ($adds) {
                                        ?>
                                            <td><input type=text id="CTLOSADD" name="CTLOSADD" value="<?php echo attr($OSADD); ?>"></td>
                                    <?php } ?>
                                </tr>
                                <tr>
                                    <td colspan="2" class="right bold text-uppercase"><?php echo xlt('Quantity:'); ?></td>
                                    <td colspan="4" class="left"><input id="CTLOSQUANTITY" name="CTLOSQUANTITY" value="<?php echo attr($CTLOSQUANTITY); ?>" type="text" class="left" /></td>
                                </tr>

                                <?php if ($CTL_COMMENTS > '') { ?>
                                    <tr>
                                        <td class="right bold red" colspan="2"
                                            style="vertical-align:top;"><?php echo xlt('Comments'); ?>:</u></td>
                                        <td colspan="4" class="left">
                                            <textarea cols="30" rows="4" id="COMMENTS" name="COMMENTS"><?php echo text($CTL_COMMENTS); ?></textarea>
                                        </td>
                                    </tr>
                                <?php } ?>
                            </table>
                            <?php
                    } ?>
                </td>
            </tr>
            <tr>
                <?php
                    // The signature belongs to the Rx's rendering provider, not
                    // whoever happens to be viewing/printing it — otherwise only
                    // the creator ever sees ink. Fall back to the session user
                    // when the record carries no provider.
                    $sigUid = EyeFormData::integer($prov_data['id'] ?? 0);
                if ($sigUid <= 0) {
                    $sigUid = EyeFormData::integer($session->get('authUserID'));
                }
                    $canEditSignature = $sigUid > 0 && $authUserId === $sigUid;
                    $providerSignature = ProviderSignature::fromGlobals(OEGlobalsBag::getInstance());
                    $signature = $providerSignature->path($sigUid);
                if (file_exists($signature)) {
                    // Cache-bust so a re-uploaded signature replaces the old
                    // one in the browser instead of showing the cached copy.
                    $sigMtime = EyeFormData::integer(@filemtime($signature));
                    ?>
                <td class="center" style="margin:25px auto;text-align:center;">
                            <span style="display:inline-block;">
                                <img src='<?php echo attr($providerSignature->url($sigUid) . '?' . QueryString::build(['t' => $sigMtime])); ?>'
                                     style="width:240px;height:85px;border-block-end: 1pt solid black;margin:5px auto;display:block;"/>
                            </span><br/>

                    <?php
                } else {
                    ?>
                <td class="center">
                    <hr style="border:solid 1px black;width:50%;margin:0.5in auto 0;" />
                    <?php
                } ?>

                    <?php echo xlt('Provider'); ?>
                    : <?php echo text($prov_data['fname']); ?> <?php echo text($prov_data['lname']);
                    if ($prov_data['suffix']) {
                        echo ", " . $prov_data['suffix'];
                    } ?>
                    <?php if (isset($prov_data['state_license_number']) && is_string($prov_data['state_license_number'])) { ?>
                        <br/><?php echo xlt('State License Number'); ?>: <?php echo text($prov_data['state_license_number']); ?>
                    <?php } ?>

                    <?php echo xlt('e-signed'); ?> <input type="checkbox" checked="checked" disabled>
                    <?php if ($canEditSignature) { ?>
                        <a href="#" class="no-print" style="font-size:.85rem;margin-left:10px;"
                           onclick="openEyeAssetEditor('signature', <?php echo attr_js(EyeFormData::text($sigUid)); ?>); return false;"><?php echo xlt('Edit'); ?></a>
                    <?php } ?>
                </td>
            </tr>
            <tr class="no-print">
                <td>
                    <div class="text-center">
                        <a href='#' class='btn btn-primary btn-print mt-3' id='printbutton'>
                            <?php echo xlt('Print Rx'); ?>
                        </a>
                        <div class="no-print mt-1" style="font-size:.85rem;color:#555;">
                            <?php echo xlt('* Printing also saves a PDF copy in OpenEMR.'); ?>
                        </div>
                    </div>
                </td>
            </tr>
        </table>
    </div>
</form>
</div>

</body>
<script>
    $(function () {
        // Reapply the prescription snapshot taken before the asset-editor reload
        // (see openEyeAssetEditor). Unknown names are ignored.
        try {
            var rxSnapshotRaw = sessionStorage.getItem('eyeMagRxAssetSnapshot');
            if (rxSnapshotRaw) {
                sessionStorage.removeItem('eyeMagRxAssetSnapshot');
                var rxSnapshot = JSON.parse(rxSnapshotRaw);
                $('#Spectacle').find('input, select, textarea').each(function () {
                    if (!this.name) { return; }
                    if (this.type === 'checkbox' || this.type === 'radio') {
                        if (rxSnapshot[this.name + '::' + this.value]) { this.checked = true; }
                    } else if (Object.prototype.hasOwnProperty.call(rxSnapshot, this.name)) {
                        $(this).val(rxSnapshot[this.name]);
                    }
                });
            }
        } catch (e) {}
        $('.header').click(function () {
            var $this = $(this);
            $(this).nextUntil('tr.header').slideToggle(100).promise().done(function () {
                $this.find('span').html(function (_, value) {
                    return value == '<i class="fa fa-plus-square-o"></i>' ? '<i class="fa fa-minus-square-o"></i>' : '<i class="fa fa-plus-square-o"></i>';
                });
            });
        });
        <?php
        // $detailed is set inside the CTL/non-CTL table branches above; default
        // to '0' for the case where neither branch executes (no PD/prism data
        // and no contact-lens row), so the header stays collapsed by default.
        $detailed ??= '0';
        if (!$detailed) {
            echo "$('.header').trigger('click');";
        } ?>

        $("input[name$='PD']").blur(function () {
            //make it all caps
            var str = $(this).val();
            str = str.toUpperCase();
            $(this).val(str);
        });
        $('input[name$="SPH"]').blur(function () {
            var mid = ($(this).val() || '').trim();
            mid = mid.replace(/=/g, "+");
            if (mid === '') {
                $(this).val('');
                return;
            }
            if (mid.match(/PLANO/i)) {
                $(this).val('PLANO');
                return;
            }
            var sign = '';
            if (/^[\+\-]/.test(mid)) {
                sign = mid.charAt(0);
                mid = mid.substring(1);
            }
            // Bare quarter-diopter values like 25/50/75/100 mean 0.25/0.50/0.75/1.00.
            if (!mid.match(/\./) && /^(00|25|50|75|\d{1,2}(00|25|50|75))$/.test(mid) && Number(mid) >= 25) {
                mid = String(Number(mid) / 100);
            }
            // Quarter-diopter shorthand: a single .2/.7 decimal means .25/.75.
            if (/^\d*\.\d$/.test(mid) && /\.[27]$/.test(mid)) {
                mid += '5';
            }
            var num = Number(mid);
            if (!isNaN(num) && isFinite(num)) {
                if (sign === '') { sign = '+'; }
                var fixed = num.toFixed(2);
                mid = (sign === '-' ? '-' : '+') + fixed;
            } else if (mid !== '') {
                mid = (sign || '+') + mid;
            }
            $(this).val(mid);
        });

        $("input[name$='ADD'],input[name$='ADD2']").blur(function () {
            var add = $(this).val();
            add = add.replace(/=/g, "+");
            //if add is one digit, eg. 2, make it +2.00
            if (add.match(/^\d{1}$/)) {
                add = "+" + add + ".00";
            }
            //if add is '+'one digit, eg. +2, make it +2.00
            if (add.match(/^\+\d{1}$/)) {
                add = add + ".00";
            }
            //if add is 2.5 or 2.0 make it 2.50 or 2.00
            if (add.match(/\.[05]$/)) {
                add = add + '0';
            }
            //if add is 2.2 or 2.7 make it 2.25 or 2.75
            if (add.match(/\.[27]$/)) {
                add = add + '5';
            }
            //if add is +2. make it +2.00
            if (add.match(/\.$/)) {
                add = add + '00';
            }
            if ((!add.match(/\./)) && (add.match(/(0|25|50|75)$/))) {
                var front = add.match(/([\+]?\d{0,1})(00|25|50|75)/)[1];
                var back = add.match(/([\+]?\d{0,1})(00|25|50|75)/)[2];
                if (front == '') front = '0';
                add = front + "." + back;
            }
            if (!add.match(/^(\+)/) && (add.length > 0)) {
                add = "+" + add;
            }
            $(this).val(add);
            if (this.id == "ODADD2") $('#OSADD2').val(add);
            if (this.id == "ODMIDADD") $('#OSMIDADD').val(add);
            if (this.id == "CTLODADD") $('#CTLOSADD').val(add);
        });

        $("input[name$='AXIS']").blur(function () {
            // Make this a 3 digit leading zeros number.
            // we are not translating text to numbers, just numbers to
            // a 3 digit format with leading zeroes as needed.
            // assume the end user KNOWS there are only numbers presented and
            // more than 3 digits is a mistake...
            // (although this may change with topographic answer)
            var axis = $(this).val();
            var group = this.name.replace("AXIS", "CYL");
            ;
            var cyl = $("#" + group).val();
            if ((cyl > '') && (cyl != 'SPH')) {
                if (!axis.match(/\d\d\d/)) {
                    if (!axis.match(/\d\d/)) {
                        if (!axis.match(/\d/)) {
                            axis = '0';
                        }
                        axis = '0' + axis;
                    }
                    axis = '0' + axis;
                }
            } else {
                axis = '';
            }
            $(this).val(axis);
        });
        $("[name$='CYL']").blur(function () {
            var mid = $(this).val();
            var group = this.name.replace("CYL", "SPH");
            ;
            var sphere = $("#" + group).val();
            if (((mid.length == 0) && (sphere.length > 0)) || (mid.match(/sph/i))) {
                $(this).val('SPH');
                var axis = this.name.replace("CYL", "AXIS");
                $("#" + axis).val('');
                return;
            } else if (sphere.length > 0) {
                if (mid.match(/^[\+\-]?\d{1}$/)) {
                    mid = mid + ".00";
                }
                if (mid.match(/^(\d)(\d)$/)) {
                    mid = mid[0] + '.' + mid[1];
                }
                //if mid is 2.5 or 2.0 make it 2.50 or 2.00
                if (mid.match(/\.[05]$/)) {
                    mid = mid + '0';
                }
                //if mid is 2.2 or 2.7 make it 2.25 or 2.75
                if (mid.match(/\.[27]$/)) {
                    mid = mid + '5';
                }
                //if mid is +2. make it +2.00
                if (mid.match(/\.$/)) {
                    mid = mid + '00';
                }
                if (mid.match(/([\+\-]?\d{0,2})\.?(00|25|50|75)/)) {
                    var front = mid.match(/([\+\-]?\d{0,2})\.?(00|25|50|75)/)[1];
                    var back = mid.match(/([\+\-]?\d{0,2})\.?(00|25|50|75)/)[2];
                    if (front == '') front = '0';
                    mid = front + "." + back;
                }
                if (!mid.match(/^(\+|\-){1}/) && (sphere.length > 0)) {
                    //Since it doesn't start with + or - then give it '+'
                    mid = "+" + mid;
                }
                $(this).val(mid);
            }
        });
        $("input,textarea,text,checkbox").change(function () {
            submit_form($(this));
        });
        $("#reverse").click(function () {
            //alert('Start');
            reverse_cylinder('');
            //alert('Finish');

        });
        $("input[name$='SPH'],input[name$='CYL']").on('keyup', function (e) {
            if (e.keyCode == '61' || e.keyCode == '74') {
                now = $(this).val();
                now = now.replace(/=/g, "+").replace(/^j/g, "J");
                $(this).val(now);
            }
        });

    });
</script>
</html>

<?php
    $content = (string) ob_get_clean();

    // mPDF cannot render the interactive screen form (it ignores the print
    // stylesheet, so inputs arrive as boxed HTML fields, the Print Rx button
    // prints, and the fixed-width screen wrapper defeats centering). For the
    // saved PDF only, transform the captured HTML into a static document:
    // drop scripts/controls/no-print elements, replace inputs with their
    // values, and lay the panel out with explicit pt widths that mPDF honors.
    $staticizeRxForPdf = static function (string $html): string {
        $prevErrors = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (!$doc->loadHTML('<?xml encoding="UTF-8"?>' . $html)) {
                return $html;
            }
            $collect = static function (\DOMNodeList $list): array {
                $nodes = [];
                foreach ($list as $node) {
                    $nodes[] = $node;
                }
                return $nodes;
            };
            $hasClass = static function (\DOMNode $node, string ...$classes): bool {
                if (!$node instanceof \DOMElement) {
                    return false;
                }
                $tokens = Preg::split('/\s+/', trim($node->getAttribute('class')));
                return array_intersect($tokens, $classes) !== [];
            };
            foreach (['script', 'style', 'link', 'iframe', 'button'] as $tag) {
                foreach ($collect($doc->getElementsByTagName($tag)) as $el) {
                    if ($el instanceof \DOMNode) {
                        $el->parentNode?->removeChild($el);
                    }
                }
            }
            // mPDF ignores display:block on spans, so visible field boxes are
            // nested one-cell tables (which mPDF does lay out at 100% width).
            $makeFieldBox = static function (string $text, bool $center = true) use ($doc): \DOMElement {
                $table = $doc->createElement('table');
                $table->setAttribute('width', '100%');
                $table->setAttribute('class', 'rx-field-box');
                $table->setAttribute('style', 'width:100%;border:1px solid #999999;border-collapse:collapse;background-color:#ffffff;');
                $row = $doc->createElement('tr');
                $cell = $doc->createElement('td');
                $cell->setAttribute('style', 'padding:3pt 5pt;font-size:11pt;' . ($center ? 'text-align:center;' : 'text-align:left;'));
                foreach (Preg::split('/\r\n|\r|\n/', $text) as $i => $line) {
                    if ($i > 0) {
                        $cell->appendChild($doc->createElement('br'));
                    }
                    $cell->appendChild($doc->createTextNode($line));
                }
                $row->appendChild($cell);
                $table->appendChild($row);
                return $table;
            };
            foreach ($collect($doc->getElementsByTagName('*')) as $el) {
                if (!$el instanceof \DOMElement || $el->parentNode === null) {
                    continue;
                }
                if ($hasClass($el, 'no-print', 'btn-print', 'rx-print-hide-col', 'rx-pd-cell', 'rx-print-only-cell') || $el->getAttribute('id') === 'printbutton') {
                    $el->parentNode->removeChild($el);
                    continue;
                }
                if ($hasClass($el, 'rx-pdf-field')) {
                    $fieldText = trim($el->textContent);
                    $centerField = !$hasClass($el, 'rx-pdf-field-left');
                    $el->parentNode->replaceChild($makeFieldBox($fieldText !== '' ? $fieldText : str_repeat("\u{00A0}", 6), $centerField), $el);
                    continue;
                }
                switch (strtolower($el->tagName)) {
                    case 'input':
                        $type = strtolower($el->getAttribute('type') ?: 'text');
                        if (in_array($type, ['hidden', 'checkbox', 'radio', 'submit', 'button', 'file'], true)) {
                            $el->parentNode->removeChild($el);
                        } else {
                            // Keep a visible field box on paper (border + white
                            // background), matching the browser-printed Rx.
                            $value = trim($el->getAttribute('value'));
                            $el->parentNode->replaceChild($makeFieldBox($value !== '' ? $value : str_repeat("\u{00A0}", 6)), $el);
                        }
                        break;
                    case 'textarea':
                        $parent = $el->parentNode;
                        $text = trim($el->textContent);
                        $parent->insertBefore($makeFieldBox($text !== '' ? $text : str_repeat("\u{00A0}", 6), false), $el);
                        $parent->removeChild($el);
                        break;
                    case 'select':
                        $chosen = '';
                        foreach ($el->getElementsByTagName('option') as $opt) {
                            if ($chosen === '') {
                                $chosen = trim($opt->textContent);
                            }
                            if ($opt->hasAttribute('selected')) {
                                $chosen = trim($opt->textContent);
                                break;
                            }
                        }
                        $el->parentNode->replaceChild($makeFieldBox($chosen !== '' ? $chosen : str_repeat("\u{00A0}", 6)), $el);
                        break;
                    case 'a':
                    case 'form':
                        $parent = $el->parentNode;
                        while ($el->firstChild !== null) {
                            $parent->insertBefore($el->firstChild, $el);
                        }
                        $parent->removeChild($el);
                        break;
                }
            }
            $head = $doc->getElementsByTagName('head')->item(0);
            if ($head instanceof \DOMElement) {
                while ($head->firstChild !== null) {
                    $head->removeChild($head->firstChild);
                }
                $meta = $doc->createElement('meta');
                $meta->setAttribute('charset', 'UTF-8');
                $head->appendChild($meta);
                $style = $doc->createElement('style');
                $style->appendChild($doc->createTextNode(
                    'body{font-family:sans-serif;font-size:12pt;color:#000000;}'
                    . 'table{border-collapse:collapse;}'
                    . '#SpectacleRx td,#CTLRx td{padding:9pt 12pt;vertical-align:middle;font-size:12.5pt;}'
                    . '.text-right{text-align:right;}'
                    . '.text-center,.center{text-align:center;}'
                    . '.font-weight-bold,.bold{font-weight:bold;}'
                    . '.underline{text-decoration:underline;}'
                    . '.text-nowrap{white-space:nowrap;}'
                    . '.align-middle{vertical-align:middle;}'
                    . '#SpectacleRx hr,#CTLRx hr{display:none;}'
                    . '#SpectacleRx tr.center td{text-align:center;}'
                    . '.rx-field-box{border:1px solid #999999;background-color:#ffffff;}'
                    . '.rx-title-row td{font-size:15pt;font-weight:bold;padding-top:9pt;}'
                    . '.rx-treat-grid td{padding:2pt 4pt;font-size:12.5pt;}'
                    . '.rx-type-title{text-align:right;}'
                ));
                $head->appendChild($style);
            }
            $body = $doc->getElementsByTagName('body')->item(0);
            if ($body instanceof \DOMElement) {
                $body->removeAttribute('background');
                $body->setAttribute('style', 'margin:0;');
            }
            $panelList = (new \DOMXPath($doc))->query("//table[@id='SpectacleRx' or @id='CTLRx']");
            $panel = $panelList !== false ? $panelList->item(0) : null;
            if ($panel instanceof \DOMElement) {
                $panel->setAttribute('align', 'center');
                $panel->setAttribute('style', 'width:440pt;table-layout:fixed;margin-left:auto;margin-right:auto;border:1px solid #555555;border-radius:14pt;border-collapse:separate;background:#ffffff;');
                $firstRow = $panel->getElementsByTagName('tr')->item(0);
                if ($firstRow !== null) {
                    $firstRow->setAttribute('class', trim($firstRow->getAttribute('class') . ' rx-title-row'));
                }
                if ($panel->getAttribute('id') === 'SpectacleRx') {
                    // Explicit first-row column widths: mPDF otherwise distributes
                    // the full panel width across the (mostly empty) label columns.
                    $widths = match ($panel->getElementsByTagName('tr')->item(0)?->getElementsByTagName('td')->length ?? 0) {
                        5 => ['36pt', '84pt', '84pt', '84pt', '152pt'],
                        7 => ['40pt', '85pt', '85pt', '85pt', '80pt', '75pt', '70pt'],
                        6 => ['30pt', '66pt', '66pt', '66pt', '84pt', '128pt'],
                        default => ['40pt', '60pt', '95pt', '95pt', '95pt', '135pt'],
                    };
                    foreach ($panel->getElementsByTagName('tr')->item(0)?->getElementsByTagName('td') ?? [] as $i => $cell) {
                        if (isset($widths[$i])) {
                            $cell->setAttribute('style', 'width:' . $widths[$i] . ';');
                        }
                    }
                }
                $ancestor = $panel->parentNode;
                while ($ancestor instanceof \DOMElement && strtolower($ancestor->tagName) !== 'body') {
                    switch (strtolower($ancestor->tagName)) {
                        case 'td':
                            $ancestor->setAttribute('align', 'center');
                            $ancestor->setAttribute('style', 'text-align:center;');
                            break;
                        case 'table':
                            $ancestor->setAttribute('width', '100%');
                            $ancestor->setAttribute('style', 'width:100%;border-collapse:collapse;');
                            break;
                        case 'div':
                            $isWrap = $hasClass($ancestor, 'rx-form-wrap');
                            $ancestor->setAttribute('style', 'width:100%;margin:' . ($isWrap ? '14pt' : '0') . ' auto 0 auto;text-align:center;');
                            break;
                    }
                    $ancestor = $ancestor->parentNode;
                }
            }
            // The saved PDF is a server-rendered copy, not a capture of the
            // browser printout, so mark when it was generated.
            $bodyEl = $doc->getElementsByTagName('body')->item(0);
            if ($bodyEl !== null) {
                $footer = $doc->createElement('p');
                $footer->setAttribute('style', 'text-align:center;font-size:9pt;color:#666666;margin-top:18pt;');
                $tzName = OEGlobalsBag::getInstance()->getString('practice_timezone');
                $savedAt = in_array($tzName, \DateTimeZone::listIdentifiers(), true)
                    ? new \DateTimeImmutable('now', new \DateTimeZone($tzName))
                    : new \DateTimeImmutable();
                $footer->appendChild($doc->createTextNode(xlt('Saved on') . ': ' . $savedAt->format('m/d/Y H:i')));
                $bodyEl->appendChild($footer);
            }
            $out = $doc->saveHTML();
            if ($out === false) {
                return $html;
            }
            return Preg::replace('/^<\?xml[^>]*\?>/', '', $out);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    };

    $savePdf = CurrentRequest::get()->request->get('save_pdf', CurrentRequest::get()->query->get('save_pdf')) ?? '';
    if (in_array($savePdf, ['1', 1, true], true)) {
        header('Content-Type: application/json');
        try {
            // Filing a document is a write: require the same CSRF-validated
            // POST the prescription form itself sends, plus document
            // add/write permission and patient scoping, before any rendering.
            if (CurrentRequest::get()->getMethod() !== 'POST') {
                throw new \RuntimeException('Glasses Rx PDF save requires POST');
            }
            $csrfToken = CurrentRequest::get()->request->get('csrf_token_form');
            if (!is_string($csrfToken) || $csrfToken === '' || !CsrfUtils::verifyCsrfToken($csrfToken, $session)) {
                throw new \RuntimeException('Glasses Rx PDF save CSRF validation failed');
            }
            if (!AclMain::aclCheckCore('patients', 'docs', '', ['write', 'addonly'])) {
                throw new \RuntimeException('Glasses Rx PDF save document permission denied');
            }
            $requestedPid = CurrentRequest::get()->request->get('pid', CurrentRequest::get()->query->get('pid'));
            if ($requestedPid !== null && EyeFormData::integer($requestedPid) !== EyeFormData::integer($pid)) {
                throw new \RuntimeException('Glasses Rx PDF save patient mismatch');
            }
            $requestedEncounter = CurrentRequest::get()->request->get('encounter', CurrentRequest::get()->query->get('encounter'));
            if ($requestedEncounter !== null && trim(EyeFormData::text($requestedEncounter)) !== '' && EyeFormData::integer($requestedEncounter) !== EyeFormData::integer($encounter)) {
                throw new \RuntimeException('Glasses Rx PDF save encounter mismatch');
            }
            try {
                $config_mpdf = ConfigMpdf::getConfigMpdf();
                $pdf = new Mpdf($config_mpdf);
                if ($session->get('language_direction') === 'rtl') {
                    $pdf->SetDirectionality('rtl');
                }
                $pdf->WriteHTML($staticizeRxForPdf($content));
                $pdfBytes = EyeFormData::text($pdf->Output('', 'S'));
            } catch (\Mpdf\MpdfException $e) {
                // mPDF reports render failures as ErrorException subclasses; re-wrap
                // them so the ordinary error response below handles the failure.
                throw new \RuntimeException('Eye Form Rx PDF render failed', 0, $e);
            }

            // $pid/$encounter stay as validated when the form was resolved
            // above; mismatches were rejected before rendering. Never
            // re-read them from the request here, or the PDF of one patient
            // could be filed in another patient's chart.
            if (
                QueryUtils::fetchSingleValue(
                    "SELECT form_id FROM forms WHERE pid = ? AND encounter = ? AND formdir = 'eye_mag' AND deleted = 0",
                    'form_id',
                    [$pid, $encounter]
                ) === null
            ) {
                throw new \RuntimeException('Glasses Rx PDF save source form not found');
            }
            // Resolve the Glasses Rx category by name; never assume a fixed id
            // (fresh installs, upgraded installs, and restored backups allocate
            // category ids differently). Create it under 'Encounters - Eye' on
            // first use so installs that predate the seed SQL (or never ran the
            // upgrade) still file the PDF visibly. CategoryTree inserts with a
            // proper nested-set shift and allocates the id from categories_seq,
            // mirroring eye_mag_ensure_handout_category().
            $rxCategory = QueryUtils::querySingleRow(
                "SELECT id FROM categories WHERE name = 'Glasses Rx - Eye' ORDER BY id LIMIT 1"
            );
            $categoryId = EyeFormData::integer($rxCategory['id'] ?? 0);
            if ($categoryId <= 0) {
                $lockName = 'eye_mag_glasses_rx_category';
                $lock = QueryUtils::querySingleRow("SELECT GET_LOCK(?, 5) AS acquired", [$lockName]);
                if (EyeFormData::integer($lock['acquired'] ?? 0) !== 1) {
                    throw new \RuntimeException('Glasses Rx category lock unavailable');
                }
                try {
                    $rxCategory = QueryUtils::querySingleRow(
                        "SELECT id FROM categories WHERE name = 'Glasses Rx - Eye' ORDER BY id LIMIT 1"
                    );
                    $categoryId = EyeFormData::integer($rxCategory['id'] ?? 0);
                    if ($categoryId <= 0) {
                        $parent = QueryUtils::querySingleRow(
                            "SELECT id FROM categories WHERE name = 'Encounters - Eye' ORDER BY id LIMIT 1"
                        );
                        $parentId = EyeFormData::integer($parent['id'] ?? 0);
                        if ($parentId <= 0) {
                            throw new \RuntimeException('Encounters - Eye category not found');
                        }
                        require_once($srcdir . '/classes/Tree.class.php');
                        require_once($srcdir . '/classes/CategoryTree.class.php');
                        $tree = new CategoryTree(1);
                        $categoryId = EyeFormData::integer($tree->add_node($parentId, 'Glasses Rx - Eye', 'RX'));
                    }
                } finally {
                    QueryUtils::querySingleRow("SELECT RELEASE_LOCK(?) AS released", [$lockName]);
                }
            }
            if ($categoryId <= 0) {
                throw new \RuntimeException('Glasses Rx category unavailable');
            }
            $rxCategorySpec = QueryUtils::querySingleRow(
                "SELECT aco_spec FROM categories WHERE id = ?",
                [$categoryId]
            );
            if (!AclMain::aclCheckAcoSpec(EyeFormData::text($rxCategorySpec['aco_spec'] ?? ''))) {
                throw new \RuntimeException('Glasses Rx PDF save category permission denied');
            }
            $ptName = trim(EyeFormData::text($pat_data['fname'] ?? '') . '_' . EyeFormData::text($pat_data['lname'] ?? ''));
            $ptName = Preg::replace('/[^A-Za-z0-9_-]+/', '_', $ptName);
            $ptName = trim($ptName, '_');
            $ptId = EyeFormData::text($pat_data['pubpid'] ?? $pid);
            $ptId = Preg::replace('/[^A-Za-z0-9_-]+/', '_', $ptId);
            $ref = Preg::replace('/[^A-Za-z0-9_-]+/', '_', EyeFormData::text($REFTYPE));
            $name = date('Y-m-d') . '_' . $ptId . '_' . ($ptName !== '' ? $ptName . '_' : '') . $ref . '.pdf';

            $document = new Document();
            $result = $document->createDocument(
                (string) $pid,
                $categoryId,
                $name,
                'application/pdf',
                $pdfBytes,
                '',
                1,
                0,
                null,
                null,
                null,
                null,
                EyeFormData::text($encounter)
            );
            if ($result !== '') {
                echo json_encode(['success' => false, 'error' => xlt('The PDF could not be saved.') . ' ' . text($result)]);
            } else {
                echo json_encode(['success' => true, 'message' => xlt('Glasses Rx saved as PDF.')]);
            }
        } catch (\RuntimeException $e) {
            ServiceContainer::getLogger()->error('SpectacleRx PDF save failed', ['exception' => $e]);
            echo json_encode(['success' => false, 'error' => xlt('The PDF could not be generated.')]);
        }
        exit;
    }

    echo $content;
    exit;
    ?>
