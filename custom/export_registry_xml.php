<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ensoftek
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

 // This program exports report to PQRI 2009 XML format.


require_once("../interface/globals.php");
require_once "../library/options.inc.php";
require_once("../library/clinical_rules.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Cqm\PQRIXml;

if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med: Export Registry XML", xl("Export Registry XML"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

//Remove time limit, since script can take many minutes
set_time_limit(0);

// Set the "nice" level of the process for these reports. When the "nice" level
// is increased, these cpu intensive reports will have less affect on the performance
// of other server activities, albeit it may negatively impact the performance
// of this report (note this is only applicable for linux).
if (!empty(OEGlobalsBag::getInstance()->get('cdr_report_nice'))) {
    proc_nice(OEGlobalsBag::getInstance()->get('cdr_report_nice'));
}

function getLabelNumber($label): string
{

    if (strlen((string) $label) == 0) {
        return "1";
    }

    $tokens = explode(" ", (string) $label);

    $num_tokens = count($tokens);
    if ($tokens[$num_tokens - 1] != null) {
        if (is_numeric($tokens[$num_tokens - 1])) {
            return $tokens[$num_tokens - 1];
        }
    }

    return "1";
}

function getMeasureNumber($row)
{
    if (!empty($row['cqm_pqri_code']) || !empty($row['cqm_nqf_code'])) {
        if (!empty($row['cqm_pqri_code'])) {
            return $row['cqm_pqri_code'];
        }

        if (!empty($row['cqm_nqf_code'])) {
            return $row['cqm_nqf_code'];
        }
    } else {
        return "";
    }
}


// Collect parameters (set defaults if empty)
$target_date = (CurrentRequest::get()->query->has('target_date')) ? trim((string) InputString::of(CurrentRequest::get()->query, 'target_date')) : date('Y-m-d H:i:s');
$nested = (CurrentRequest::get()->query->has('nested')) ? trim((string) InputString::of(CurrentRequest::get()->query, 'nested')) : 'false';
$xml = new PQRIXml();

// Add the XML parent tag.
$xml->open_submission();

// Add the file audit data
$xml->add_file_audit_data();

// Add the registry entries
if ($nested === 'false') {
    $xml->add_registry('A');
} else {
    $xml->add_registry('E');
}


// Add the measure groups.
if ($nested === 'false') {
        // Collect results (note using the batch method to decrease memory overhead and improve performance)
    $dataSheet = test_rules_clinic_batch_method('collate_outer', 'cqm_2011', $target_date, 'report', '', '');
} else {
        // Collect results (note using the batch method to decrease memory overhead and improve performance)
    $dataSheet = test_rules_clinic_batch_method('collate_inner', 'cqm_2011', $target_date, 'report', 'cqm', 'plans');
}

$firstProviderFlag = true;
$firstPlanFlag = true;
$existProvider = false;

if ($nested === 'false') {
     $xml->open_measure_group('X');
}

foreach ($dataSheet as $row) {
    if (isset($row['is_main']) || isset($row['is_sub'])) {
        if (isset($row['is_main'])) {
            // Add PQRI measures
            $pqri_measures = [];
            $pqri_measures['pqri-measure-number'] =  getMeasureNumber($row);
            $pqri_measures['patient-population'] = getLabelNumber($row['population_label']);
            $pqri_measures['numerator'] = getLabelNumber($row['numerator_label']);
            $pqri_measures['eligible-instances'] = $row['pass_filter'];
            $pqri_measures['meets-performance-instances'] = $row['pass_target'];
            $pqri_measures['performance-exclusion-instances'] =  $row['excluded'];
            $performance_not_met_instances = (int)$row['pass_filter'] - (int)$row['pass_target'] - (int)$row['excluded'];
            $pqri_measures['performance-not-met-instances'] = (string)$performance_not_met_instances;
            $pqri_measures['performance-rate'] = $row['percentage'];
            $pqri_measures['reporting-rate'] = (($row['pass_filter'] - $row['excluded']) / $row['pass_filter']) * 100;
                $pqri_measures['reporting-rate'] .= '%';
            $xml->add_pqri_measures($pqri_measures);
        } else { // $row[0] == "sub"
        }
    } elseif (isset($row['is_provider'])) {
        if ($firstProviderFlag == false) {
             $xml->close_provider();
        }

         // Add the provider
        $physician_ids = [];
        if (!empty($row['npi']) || !empty($row['federaltaxid'])) {
            if (!empty($row['npi'])) {
                $physician_ids['npi'] = $row['npi'];
            }

            if (!empty($row['federaltaxid'])) {
                $physician_ids['tin'] = $row['federaltaxid'];
            }
        }

         $physician_ids['encounter-from-date'] = '01-01-' . date('Y', strtotime($target_date));
         $physician_ids['encounter-to-date'] = '12-31-' . date('Y', strtotime($target_date));

         $xml->open_provider($physician_ids);
         $firstProviderFlag = false;
         $existProvider = true;
    } else { // isset($row['is_plan'])
        if ($firstPlanFlag == false) {
            if ($firstProviderFlag == false) {
                $xml->close_provider();
            }

            if ($nested === 'true') {
                $xml->close_measure_group();
            }
        }

        if ($nested === 'true') {
            $xml->open_measure_group($row['cqm_measure_group']);
        }

         $firstPlanFlag = false;
         $firstProviderFlag = true; // Reset the provider flag
    }
}

if ($existProvider) {
    $xml->close_provider();
    $xml->close_measure_group();
}

$xml->close_submission();

?>

<html>
<head>
<?php Header::setupHeader('opener'); ?>
<title><?php echo xlt('Export PQRI Report'); ?></title>
</head>
<body>

<p><?php echo xlt('The exported data appears in the text area below. You can copy and paste this into an email or to any other desired destination.'); ?></p>

<center>
<form>

<textarea rows='50' cols='500' style='width:95%' readonly>
<?php echo $xml->getXml(); ?>
</textarea>

<p><input type='button' value='<?php echo xla('OK'); ?>' onclick='window.close()' /></p>
</form>
</center>

</body>
</html>
