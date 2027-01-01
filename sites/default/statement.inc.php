<?php

/**
 * This is a template for printing patient statements and collection
 * letters.  You must customize it to suit your practice.  If your
 * needs are simple then you do not need programming experience to do
 * this - just read the comments and make appropriate substitutions.
 * All you really need to do is replace the [strings in brackets].
 *
 * @package OpenEMR
 * @author Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2006 Rod Roark <rod@sunsetsystems.com>
 * @author Bill Cernansky <bill@mi-squared.com>
 * @copyright Copyright (c) 2009 Bill Cernansky <bill@mi-squared.com>
 * @author Tony McCormick <tony@mi-squared.com>
 * @copyright Copyright (c) 2009 Tony McCormick <tony@mi-squared.com>
 * @author Raymond Magauran <magauran@medfetch.com>
 * @copyright Copyright (c) 2016 Raymond Magauran <magauran@medfetch.com>
 * @author Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2017 Jerry Padgett <sjpadgett@gmail.com>
 * @author Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2020 Stephen Waite <stephen.waite@cmsvt.com>
 * @author Daniel Pflieger <daniel@growlingflea.com>
 * @copyright Copyright (c) 2018 Daniel Pflieger <daniel@growlingflea.com>
 * @link https://github.com/openemr/openemr/tree/master
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Billing\Statement\StatementAgingLine;
use OpenEMR\Billing\StatementEnvelope;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Opt-in for this copy of the statement template.
 *
 * A site that kept an older statement.inc.php does not define this class,
 * and the PDF margins stay at the stock values.
 */
final class StatementSiteTemplate
{
    private static int $sheetsOpened = 0;

    /**
     * Reset per-run sheet state so multiple statement runs in one process
     * each emit window CSS on page 1 without a leading page break.
     */
    public static function reset(): void
    {
        self::$sheetsOpened = 0;
    }

    /**
     * This copy of the statement template draws envelope windows.
     */
    public static function supportsEnvelopeWindows(): bool
    {
        return true;
    }

    /**
     * Open one windowed sheet. The first sheet in a batch stays on page one.
     * Each later sheet starts a new page, so a following statement is not
     * left off the PDF and the batch does not end on a blank page.
     */
    public static function openWindowSheet(StatementEnvelope $env): string
    {
        self::$sheetsOpened++;
        $css = self::$sheetsOpened === 1 ? $env->windowCss() : '';
        $parity = (self::$sheetsOpened % 2 === 1) ? 'stmt-env-sheet-a' : 'stmt-env-sheet-b';
        return $css . '<div class="stmt-env-sheet ' . $parity . '">';
    }
}

// The location/name of a temporary file to hold printable statements.
// May want to alter these names to allow multi-site installs out-of-the-box

$STMT_TEMP_FILE = OEGlobalsBag::getInstance()->getString('temporary_files_dir') . "/openemr_statements.txt";
$STMT_TEMP_FILE_PDF = OEGlobalsBag::getInstance()->getString('temporary_files_dir') . "/openemr_statements.pdf";

/** There are two options to print a batch of PDF statements:
 * 1.  The original statement, a text based statement, using CezPDF
 *     Altering this statement is labor intensive, but capable of being altered any way desired...
 *
 *  2.  Branded Statement, whose core is build from 1., the original statement, using mPDF.
 *
 *      To customize 2., add your practice location/images/practice_logo.gif
 *      In the base/default install this is located at '/openemr/sites/default/images/practice_logo.gif',
 *      Adjust directory paths per your installation.
 *      Further customize 2. manually in functions report_2() and create_HTML_statement(), below.
 *
 * Windowed envelopes: Administration > Billing > Statement envelope.
 */
function make_statement($stmt)
{
    $portalNotify = $_POST['form_portalnotify'] ?? null;
    $forPortal = !in_array($portalNotify, [null, '', '0', 0, false], true)
        && is_auth_portal($stmt['pid']);
    if (OEGlobalsBag::getInstance()->get('statement_appearance') == "1") {
        if ($forPortal) {
            return osp_create_HTML_statement($stmt);
        }

        return create_HTML_statement($stmt);
    }

    return create_statement($stmt, $forPortal);
}

/**
 * This prints a header for documents.  Keeps the brand uniform...
 *
 * @param string $pid patient_id
 * @param string $direction, options "web" or anything else.  Web provides apache-friendly url links.
 * @return string
 */
function report_header_2($stmt, $providerID = '1'): string
{
    $titleres = getPatientData($stmt['pid'], "fname,lname,DOB");
    // Author Daniel Pflieger - daniel@growlingflea.com
    // We get the service facility from the encounter.  In cases with multiple service facilities
    // OpenEMR sends the correct facility

    $service_query = sqlStatement("SELECT * FROM `form_encounter` fe join facility f on fe.facility_id = f.id where fe.id = ?", [$stmt['fid']]);
    $facility = sqlFetchArray($service_query);

    $DOB = oeFormatShortDate($titleres['DOB']);
    /******************************************************************/
    ob_start();
    // Use logo if it exists as 'practice_logo.gif' in the site dir
    // old code used the global custom dir which is no longer a valid
    ?>
    <table style="width:100%;">
        <tr>
            <?php
                $haveLogo = false;
            if (empty(!OEGlobalsBag::getInstance()->getString('statement_logo'))) {
                $practice_logo = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/" . convert_safe_file_dir_name(OEGlobalsBag::getInstance()->getString('statement_logo'));
            } else { // 'ya never know.
                    $practice_logo = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/practice_logo.gif"; // can see is safe...
            }

                // Author Daniel Pflieger - daniel@growlingflea.com
                // We only put space for a logo if it exists.
                // if it does we put the patient name and the service facility on a separate line.
                // Patients with long names cause formatting issues and it makes the statement look
                // unprofessional. Additionally, the end user should be able to choose the
                // statement logo from Administration -> statement.
                //
            if (is_file($practice_logo)) { // note: file_exist() will return true if path exist but not file. a truly function name misnomer.
                echo "<td style='width:15%; height: auto; text-align:center;'>\n";
                // restrain logo proportionally
                echo "<img src='" . attr($practice_logo) . "' align='left' style='width:100%; height: auto; margin:0px;'><br />\n";
                echo "</td>\n";
                $haveLogo = true;
            }
            ?>
            <td align='center' style='<?php echo ($haveLogo ? text("width:40%;max-width:50%;") : text("width:50%;") ) ?>'> <!--adds some growing room-->
                <em style="font-weight:bold;font-size:1.4em;"><?php echo text($facility['name']); ?></em><br />
                <?php echo text($facility['street']); ?><br />
                <?php echo text($facility['city']); ?>, <?php echo text($facility['state']); ?> <?php echo text($facility['postal_code']); ?><br />
                <?php echo xlt('Phone') . ': ' . text($facility['phone']); ?><br />
                <?php echo xlt('Fax') . ': ' . text($facility['fax']); ?><br />
                <br clear='all' />
            </td>
            <td align='center'>
                <em style="font-weight:bold;font-size:1.4em;"><?php echo text($titleres['fname']) . " " . text($titleres['lname']); ?></em><br />
                <b style="font-weight:bold;"><?php echo xlt('Chart Number'); ?>:</b> <?php echo text($stmt['pid']); ?><br />
                <b style="font-weight:bold;"><?php echo xlt('Generated on'); ?>:</b> <?php echo text(oeFormatShortDate()); ?><br />
                <b><?php echo xlt('Provider') . ':</b>  '; ?><?php echo text(getProviderName($providerID)); ?> <br />
            </td>
        </tr>
    </table>
    <?php
    $output = ob_get_contents();
    ob_end_clean();
    return is_string($output) ? $output : '';
}

/**
 * Modern HTML statement. Windowed profiles put remit and patient in the envelope windows.
 */
function create_HTML_statement($stmt)
{
    if (! $stmt['pid']) {
        return ""; // get out if no data
    }

# minimum_amount_due_to _print
    if ($stmt['amount'] <= (OEGlobalsBag::getInstance()->get('minimum_amount_to_print')) && OEGlobalsBag::getInstance()->getBoolean('use_statement_print_exclusion') && ($_POST['form_category'] !== "All")) {
        return "";
    }

// Facility (service location) modified by Daniel Pflieger at Growlingflea Software
    $service_query = sqlStatement("SELECT * FROM `form_encounter` fe join facility f on fe.facility_id = f.id where fe.id = ? ", [$stmt['fid']]);
    $row = sqlFetchArray($service_query);
    $clinic_name = "{$row['name']}";
    $clinic_addr = "{$row['street']}";
    $clinic_csz = "{$row['city']}, {$row['state']}, {$row['postal_code']}";


// Billing location modified by Daniel Pflieger at Growlingflea Software
    $service_query = sqlStatement("SELECT * FROM `form_encounter` fe join facility f on fe.billing_facility = f.id where fe.id = ?", [$stmt['fid']]);
    $row = sqlFetchArray($service_query);
    $remit_name = StatementEnvelope::stmtString($row, 'name');
    $env = StatementEnvelope::fromGlobals();
    $screenCopy = is_array($stmt) && ($stmt['screen_copy'] ?? false) === true;
    $windowed = $env->isWindowed() && !$screenCopy;
    [$remit_addr, $remit_csz] = StatementEnvelope::remitLines($row, $windowed);
    ob_start();
    $find_provider = sqlQuery("SELECT * FROM form_encounter " .
        "WHERE pid = ? AND encounter = ? " .
        "ORDER BY id DESC LIMIT 1", [$stmt['pid'],$stmt['encounter']]);
    $providerID = $find_provider['provider_id'] ?? '';
    if ($windowed) {
        $logoName = OEGlobalsBag::getInstance()->getString('statement_logo');
        $statementLogo = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . "/images/"
            . ($logoName !== '' ? convert_safe_file_dir_name($logoName) : "practice_logo.gif");
        $logoHtml = is_file($statementLogo)
            ? "<img src='" . attr($statementLogo) . "' alt='' style='width:1.6in;height:auto;margin:0 0 8pt 0;' />\n"
            : '';
        $toLines = [];
        foreach ([0, 1, 2, 3] as $toIndex) {
            $toLine = StatementEnvelope::stmtToLine($stmt, $toIndex);
            if ($toLine !== '') {
                $toLines[] = $toLine;
            }
        }
        if (!$env->htmlRecipientFits($toLines) || !$env->htmlRemitFits($remit_name, $remit_addr, $remit_csz)) {
            ob_end_clean();
            throw new \OpenEMR\Billing\Statement\StatementAddressException('The address does not fit the envelope window');
        }
        $header = StatementSiteTemplate::openWindowSheet($env)
            . $env->windowHtml($remit_name, $remit_addr, $remit_csz, [
                StatementEnvelope::stmtToLine($stmt, 0),
                StatementEnvelope::stmtToLine($stmt, 1),
                StatementEnvelope::stmtToLine($stmt, 2),
                StatementEnvelope::stmtToLine($stmt, 3),
            ])
            . '<div class="stmt-env-body">'
            . $logoHtml
            . '<table width="100%" style="width:100%;font-size:13pt;margin:0 0 12pt 0;"><tr>'
            . '<td valign="top"><b style="font-size:16pt;">' . text($clinic_name) . '</b><br />' . xlt('Statement') . '</td>'
            . '<td valign="top" align="right"><b style="font-size:16pt;">' . text(StatementEnvelope::stmtString($stmt, 'patient')) . '</b><br />'
            . xlt('Chart') . ': ' . text(StatementEnvelope::stmtString($stmt, 'pid')) . '<br />'
            . xlt('Date') . ': ' . text(StatementEnvelope::stmtString(['today' => oeFormatShortDate(StatementEnvelope::stmtString($stmt, 'today'))], 'today')) . '<br />'
            . '<b>' . xlt('Amount due') . ': ' . text(StatementEnvelope::stmtString($stmt, 'amount')) . '</b></td></tr></table>';
    } else {
        ?>
    <div style="padding-left:25px; page-break-after:always;">
        <?php
        $header = report_header_2($stmt, $providerID);
    }
    echo $header;

    // dunning message setup

    // insurance has paid something
    // $stmt['age'] how old is the invoice
    // $stmt['dun_count'] number of statements run
    // $stmt['level_closed'] <= 3 insurance 4 = patient

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        if ($stmt['ins_paid'] != 0 || $stmt['level_closed'] == 4) {
            // do collection messages
            switch ($stmt['age']) {
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('first_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('first_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('second_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('second_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('third_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('third_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('fourth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fourth_dun_msg_text');
                    break;
                case $stmt['age'] >= OEGlobalsBag::getInstance()->getInt('fifth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fifth_dun_msg_text');
                    break;
            }
        }
    }

    // Text only labels

    $label_addressee = xl('ADDRESSED TO');
    $label_remitto = xl('REMIT TO');
    $label_chartnum = xl('Chart Number');
    $label_insinfo = xl('Insurance information on file');
    $label_totaldue = xl('Total amount due');
    $label_payby = xl('If paying by');
    $label_cards = xl('VISA/MC/Discovery/HSA');
    $label_cardnum = xl('Card');
    $label_expiry = xl('Exp');
    $label_cvv = xl('CVV');
    $label_sign = xl('Signature');
    $label_retpay = xl('Please return this bottom part with your payment');
    $label_pgbrk = xl('STATEMENT SUMMARY');
    $label_visit = xl('Visit Date');
    $label_desc = xl('Description');
    $label_amt = xl('Amount');

    // This is the text for the top part of the page, up to but not
    // including the detail lines.  Some examples of variable fields are:
    //  %s    = string with no minimum width
    //  %9s   = right-justified string of 9 characters padded with spaces
    //  %-25s = left-justified string of 25 characters padded with spaces
    // Note that "\n" is a line feed (new line) character.
    // reformatted to handle i8n by tony

    if ($windowed) {
        $out  = "<div><pre style='font-size:12pt;line-height:1.3;margin:0;'>";
        $out .= "\n";
        $out .= sprintf("____________________ %s ____________________\n", $label_pgbrk);
        $out .= "\n";
        $out .= StatementEnvelope::htmlChargeHeading($label_visit, $label_desc, $label_amt) . "\n";
    } else {
        $out  = "<div style='margin-left:60px;margin-top:20px;'><pre>";
        $out .= "\n";
        $out .= sprintf("_______________________ %s _______________________\n", $label_pgbrk);
        $out .= "\n";
        $out .= sprintf("%-11s %-46s %s\n", $label_visit, $label_desc, $label_amt);
    }

    // This must be set to the number of lines generated above.
    $count = 5;

    $num_ages = 4;
    $aging = [];
    for ($age_index = 0; $age_index < $num_ages; ++$age_index) {
        $aging[$age_index] = 0.00;
    }

    $todays_time = strtotime(date('Y-m-d'));

    // This generates the detail lines.  Again, note that the values must be specified in the order used.
    foreach ($stmt['lines'] as $line) {
        $description = OEGlobalsBag::getInstance()->getBoolean('use_custom_statement') ? substr((string) $line['desc'], 0, 30) : $line['desc'];

        $tmp = substr((string) $description, 0, 14);
        if (in_array($tmp, ['Procedure 9920', 'Procedure 9921', 'Procedure 9200', 'Procedure 9201'], true)) {
            $description = str_replace("Procedure", xl('Office Visit') . ":", $description);
        }

        // 92002-14 are Eye Office Visit Codes

        $dos = $line['dos'];
        ksort($line['detail']);
        // suppressing individual adjustments = improved statement printing
        $adj_flag = false;
        $note_flag = false;
        $pt_paid_flag = false;
        $prev_ddate = '';
        $last_activity_date = $dos;
        foreach ($line['detail'] as $dkey => $ddata) {
            $ddate = substr((string) $dkey, 0, 10);
            if (preg_match('/^(\d\d\d\d)(\d\d)(\d\d)\s*$/', $ddate, $matches)) {
                $ddate = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
            }

            if ($ddate && $ddate > $last_activity_date) {
                $last_activity_date = $ddate;
            }

            $amount = '';

            if (!empty($ddata['pmt'])) {
                $amount = sprintf("%.2f", 0 - $ddata['pmt']);
                $desc = xl('Paid') . ' ' . substr((string) oeFormatShortDate($ddate), 0, 6) .
                    substr((string) oeFormatShortDate($ddate), 8, 2) .
                    ': ' . $ddata['src'] . ' ' . $ddata['pmt_method'] . ' ' . $ddata['insurance_company'];
                // $ddata['plv'] is the 'payer_type' field in `ar_activity`, passed in via InvoiceSummary
                if ($ddata['src'] == 'Pt Paid' || $ddata['plv'] == '0') {
                    $pt_paid_flag = true;
                    $desc = xl('Pt paid') . ' ' . substr((string) oeFormatShortDate($ddate), 0, 6) .
                    substr((string) oeFormatShortDate($ddate), 8, 2);
                }
            } elseif (!empty($ddata['rsn'])) {
                if ($ddata['chg']) {
                    // this is where the adjustments used to be printed individually
                    $adj_flag = true;
                } else {
                    if ($ddate == $prev_ddate) {
                        if ($note_flag) {
                            // only 1 note per item or results in too much detail
                            continue;
                        }

                        $desc = xl('Note') . ' ' . substr((string) oeFormatShortDate($ddate), 0, 6) .
                            substr((string) oeFormatShortDate($ddate), 8, 2) .
                            ': ' . ': ' . $ddata['rsn'] . ' ' . $ddata['pmt_method'] . ' ' . $ddata['insurance_company'];
                        $note_flag = true;
                    } else {
                        continue; // no need to print notes for 2nd insurances
                    }
                }
            } elseif ($ddata['chg'] < 0) {
                $amount = sprintf("%.2f", $ddata['chg']);
                $desc = xl('Patient Payment');
            } else {
                $amount = sprintf("%.2f", $ddata['chg']);
                $desc = $description;
            }

            if (!$adj_flag) {
                $out .= sprintf("%-10s  %-45s%8s\n", oeFormatShortDate($dos), $desc, $amount);
                ++$count;
            }

            $dos = '';
            $adj_flag = false;
            $note_flag = false;
            $prev_ddate = $ddate;
        }
        // print the adjustments summed after all other postings
        if ($line['adjust'] !== '0.00') {
            $out .= sprintf("%-10s  %-45s%8s\n", oeFormatShortDate($dos), "Insurance adjusted", sprintf("%.2f", 0 - $line['adjust']));
            ++$count;
        }

        // don't print a balance after a "Paidpatient payment since it's on it's own line
        if (!$pt_paid_flag) {
            $out .= sprintf("%-10s  %-45s%8s\n", oeFormatShortDate($dos), "Item balance ", sprintf("%.2f", ($line['amount'] - $line['paid'])));
            ++$count;
        }

        # Compute the aging bucket index and accumulate into that bucket.
        $last_activity_date = ($line['bill_date'] > $last_activity_date) ? $line['bill_date'] : $last_activity_date;
        // If first bill then make the amount due current and reset aging date
        if ($stmt['dun_count'] == '0') {
            $last_activity_date = date('Y-m-d');
            sqlStatement("UPDATE billing SET bill_date = ? WHERE pid = ? AND encounter = ?", [date('Y-m-d'), $row['pid'], $row['encounter']]);
        }
        $age_in_days = (int) (($todays_time - strtotime((string) $last_activity_date)) / (60 * 60 * 24));
        $age_index = (int) (($age_in_days - 1) / 30);
        $age_index = max(0, min($num_ages - 1, $age_index));
        $aging[$age_index] += $line['amount'] - $line['paid'];
    }

    if (!$windowed) {
        // This generates blank lines until we are at line 20.
        //  At line 20 we start middle third.
        while ($count++ < 16) {
            $out .= "\n";
        }
    }

    // Fixed text labels
    $label_ptname = xl('Name');
    $label_today = xl('Date');
    $label_due = xl('Due');
    $label_thanks = xl('Thank you for choosing');
    $label_call = xl('Please call if any of the above information is incorrect.');
    $label_prompt = xl('We appreciate prompt payment of balances due.');
    $label_dept = xl('Billing Department');
    $label_bill_phone = (!empty(OEGlobalsBag::getInstance()->getString('billing_phone_number')) ? OEGlobalsBag::getInstance()->getString('billing_phone_number') : $row['phone'] );
    $label_appointments = xl('Future Appointments') . ':';

    // This is the top portion of the page.
    $out .= $windowed ? "\n" : "\n\n\n";
    if (strlen((string) $stmt['bill_note']) != 0 && OEGlobalsBag::getInstance()->getBoolean('statement_bill_note_print')) {
        $out .= sprintf("%-46s\n", $stmt['bill_note']);
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        $out .= sprintf("%-46s\n", $dun_message);
        $count++;
    }

    $out .= "\n";
    $out .= sprintf(
        "%-s: %-25s %-s: %-14s %-s: %8s\n",
        $label_ptname,
        $stmt['patient'],
        $label_today,
        oeFormatShortDate($stmt['today']),
        $label_due,
        $stmt['amount']
    );
    $out .= "__________________________________________________________________\n";
    $out .= "\n";
    $out .= sprintf("%-s\n", $label_call);
    $out .= sprintf("%-s\n", $label_prompt);
    $out .= "\n";
    $out .= sprintf("  %-s %-25s\n", $label_dept, $label_bill_phone);
    if (OEGlobalsBag::getInstance()->getBoolean('statement_message_to_patient')) {
        $out .= "\n";
        $statement_message = OEGlobalsBag::getInstance()->getString('statement_msg_text');
        $out .= sprintf("%-40s\n", $statement_message);
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getBoolean('show_aging_on_custom_statement')) {
        # code for ageing
        $out .= "\n" . StatementAgingLine::format($aging) . "\n\n";
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement') != 0) {
        $out .= "\n";
        $num_appts = OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement');
        $next_day = mktime(0, 0, 0, date('m'), date('d') + 1, date('Y'));
        # add one day to date so it will not get todays appointment
        $current_date2 = date('Y-m-d', $next_day);
        $events = fetchNextXAppts($current_date2, $stmt['pid'], $num_appts);
        $j = 0;
        $out .= sprintf("%-s\n", $label_appointments);
        # loop to add the appointments
        for ($x = 1; $x <= $num_appts; $x++) {
            $next_appoint_date = oeFormatShortDate($events[$j]['pc_eventDate']);
            $next_appoint_time = substr((string) $events[$j]['pc_startTime'], 0, 5);
            if (strlen((string) $events[$j]['umname']) != 0) {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' . $events[$j]['umname'] . ' ' .  $events[$j]['ulname'];
            } else {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' .  $events[$j]['ulname'];
            }

            if (strlen($next_appoint_time) != 0) {
                $label_plsnote[$j] = xlt('Date') . ': ' . text($next_appoint_date) . ' ' . xlt('Time') . ' ' . text($next_appoint_time) . ' ' . xlt('Provider') . ' ' . text($next_appoint_provider);
                $out .= sprintf("%-s\n", $label_plsnote[$j]);
            }

            $j++;
            $count++;
        }
    }

    if ($windowed) {
        $out .= '</pre></div></div>';
        $out .= '<div class="stmt-env-stub">';
        $out .= '<div style="width:100%;border-top:1pt dotted black;font-size:12pt;margin:0;">';
        $out .= '<div style="text-align:center;font-size:11pt;padding:6pt 0;">' . text($label_retpay) . '</div>';
        $out .= '<table width="100%" style="width:100%;"><tr><td style="width:60%;">';
        $out .= $label_payby . ' ' . $label_cards;
        $out .= "<br />";
        $out .= $label_cardnum . ': __________________________________  ' . $label_expiry . ': ___ / ____ ' . $label_cvv . ':____<br />';
        $out .= $label_sign . '  ______________________________________________<br />';
        $out .= "</td><td style='width:2.0in;vertical-align:middle;'>";
    } else {
        while ($count++ < 29) {
            $out .= "\n";
        }
        $out .= sprintf("%-10s %s\n", null, $label_retpay);
        $out .= '</pre></div>';
        $out .= '<div style="width:7.0in;border-top:1pt dotted black;font-size:12px;margin:0px;"><br /><br />
      <table style="width:7in;margin-left:20px;"><tr><td style="width:4.5in;"><br />
 ';
        $out .= $label_payby . ' ' . $label_cards;
        $out .= "<br /><br />";
        $out .= $label_cardnum . ': __________________________________  ' . $label_expiry . ': ___ / ____ ' . $label_cvv . ':____<br /><br />';
        $out .= $label_sign . '  ______________________________________________<br />';
        $out .= "</td><td style='width:2.0in;vertical-align:middle;'>";
    }
    $practice_cards = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/visa_mc_disc_credit_card_logos_176x35.gif";
    if (file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/visa_mc_disc_credit_card_logos_176x35.gif")) {
        $out .= "<img src='$practice_cards' style='width:90px;height:auto; margin:4px auto;'><br /><p>\n<b>" .
            $label_totaldue . "</b>: " . $stmt['amount'] . "<br/>" . xlt('Payment Tracking Id') . ": " .
            text($stmt['pid']);
        $out .= "<br />" . xlt('Amount Paid') . ": _______ " . xlt('Check') . " #:</p>";
    } else {
        $out .= "<br /><p><b>" . $label_totaldue . "</b>: " . $stmt['amount'] . "<br/>" .
            xlt('Payment Tracking Id') . ": " . text($stmt['pid']) . "</p>";
        $out .= "<br /><p>" . xlt('Amount Paid') . ": _______ " . xlt('Check') . " #:</p>";
    }

    $out .= "</td></tr></table>";

    if ($windowed) {
        $out .= '</div>';
        $out .= '<div style="width:100%;border-top:1pt solid black;margin-top:8pt;padding-top:8pt;">';
        $out .= '<table width="100%" style="width:100%;margin:0;"><tr>';
        $addressed = '';
        foreach ([0, 1, 2, 3] as $toIndex) {
            $toLine = StatementEnvelope::stmtToLine($stmt, $toIndex);
            if ($toLine !== '') {
                $addressed .= text($toLine) . '<br />';
            }
        }
        $out .= '<td style="width:3.3in;vertical-align:top;text-align:left;"><b>'
            . text($label_addressee) . '</b><br />'
            . $addressed . '
      </td>
      <td style="width:3.7in;vertical-align:top;text-align:right;"><b>'
            . text($label_remitto) . '</b><br />'
            . text($remit_name) . '<br />'
            . nl2br(text($remit_addr), false) . '<br />'
            . text($remit_csz) . '
      </td>
      </tr></table>';
        $out .= '</div></div></div>';
    } else {
        $out .= '</div><br />
   <pre>';
        $to3 = StatementEnvelope::stmtToLine($stmt, 3);
        if ($to3 !== '') {
            $out .= sprintf("   %-32s\n", text($to3));
        }
        $out .= ' </pre>
  <div style="width:7.0in;border-top:1pt solid black;"><br />';
        $out .= " <table style='width:7.0in;margin:auto;'><tr>";
        $out .= '<td style="margin:auto;"></td><td style="width:3.0in;"><b>'
            . text($label_addressee) . '</b><br />'
            . text(StatementEnvelope::stmtToLine($stmt, 0)) . '<br />'
            . text(StatementEnvelope::stmtToLine($stmt, 1)) . '<br />'
            . text(StatementEnvelope::stmtToLine($stmt, 2)) . '
      </td><td style="width:0.5in;"></td>
      <td style="margin:auto;"><b>' . text($label_remitto) . '</b><br />'
            . text($remit_name) . '<br />'
            . nl2br(text($remit_addr), false) . '<br />'
            . text($remit_csz) . '
      </td>
      </tr></table>';
        $out .= "      </div></div>";
        $out .= "\014";
    }
    echo $out;
    return ob_get_clean();
}

    // This function builds a printable statement or collection letter from
    // an associative array having the following keys:
    //
    //  today   = statement date yyyy-mm-dd
    //  pid     = patient ID
    //  patient = patient name
    //  amount  = total amount due
    //  to      = array of addressee name/address lines
    //  lines   = array of lines, each with the following keys:
    //    dos     = date of service yyyy-mm-dd
    //    desc    = description
    //    amount  = charge less adjustments
    //    paid    = amount paid
    //    notice  = 1 for first notice, 2 for second, etc.
    //    detail  = associative array of details
    //
    // Each detail array is keyed on a string beginning with a date in
    // yyyy-mm-dd format, or blanks in the case of the original charge
    // items.  Its values are associative arrays like this:
    //
    //  pmt - payment amount as a positive number, only for payments
    //  src - check number or other source, only for payments
    //  chg - invoice line item amount amount, only for charges or
    //        adjustments (adjustments may be zero)
    //  rsn - adjustment reason, only for adjustments
    //
    // The returned value is a string that can be sent to a printer.
    // This example is plain text, but if you are a hotshot programmer
    // then you could make a PDF or PostScript or whatever peels your
    // banana.  These strings are sent in succession, so append a form
    // feed if that is appropriate.
    //

    // A sample of the text based format follows:

    // [Your Clinic Name]             Patient Name          2009-12-29
    // [Your Clinic Address]          Chart Number: 1848
    // [City, State Zip]              Insurance information on file
    //
    //
    // ADDRESSEE                      REMIT TO
    // Patient Name                     [Your Clinic Name]
    // patient address                  [Your Clinic Address]
    // city, state zipcode              [City, State Zip]
    //                                 If paying by VISA/MC/AMEX/Dis
    //
    // Card_____________________  Exp______ Signature___________________
    //                     Return above part with your payment
    //-----------------------------------------------------------------
    //
    // _______________________ STATEMENT SUMMARY _______________________
    //
    // Visit Date  Description                                    Amount
    //
    // 2009-08-20  Procedure 99345                                198.90
    //            Paid 2009-12-15:                               -51.50
    // ... more details ...
    //...
    //...
    // skipping blanks in example
    //
    //
    // Name: Patient Name              Date: 2009-12-29     Due:   147.40
    //_________________________________________________________________
    //
    // Please call if any of the above information is incorrect
    // We appreciate prompt payment of balances due
    //
    // [Your billing contact name]
    //  Billing Department
    //  [Your billing dept phone]

/**
 * Plain-text statement. Windowed profiles pad addresses to the envelope geometry.
 */
function create_statement($stmt, bool $forPortal = false): string
{
    if (! $stmt['pid']) {
        return ""; // get out if no data
    }

    # minimum_amount_to _print
    if ($stmt['amount'] <= (OEGlobalsBag::getInstance()->get('minimum_amount_to_print')) && OEGlobalsBag::getInstance()->getBoolean('use_statement_print_exclusion')) {
        return "";
    }

    // These are your clinics return address, contact etc.  Edit them.
    // TBD: read this from the facility table

    // Facility (service location) modified by Daniel Pflieger at Growlingflea Software
    $service_query = sqlStatement("SELECT * FROM `form_encounter` fe join facility f on fe.facility_id = f.id where fe.id = ?", [$stmt['fid']]);
    $row = sqlFetchArray($service_query);
    $clinic_name = "{$row['name']}";
    $clinic_addr = "{$row['street']}";
    $clinic_csz = "{$row['city']}, {$row['state']}, {$row['postal_code']}";


    // Billing location modified by Daniel Pflieger at Growlingflea Software
    $service_query = sqlStatement("SELECT * FROM `form_encounter` fe join facility f on fe.billing_facility = f.id where fe.id = ?", [$stmt['fid']]);
    $row = sqlFetchArray($service_query);
    $env = StatementEnvelope::fromGlobals();
    $onScreen = $forPortal || (is_array($stmt) && ($stmt['screen_copy'] ?? false) === true);
    $windowed = $env->usesWindowedText($onScreen);
    $remit_name = StatementEnvelope::stmtString($row, 'name');
    [$remit_addr, $remit_csz] = StatementEnvelope::remitLines($row, $windowed);
    if ($windowed && !$env->remitFits($remit_name, $remit_addr, $remit_csz)) {
        throw new \OpenEMR\Billing\Statement\StatementAddressException('The address does not fit the envelope window');
    }


    // Contacts
    $atres = sqlStatement("select f.attn,f.phone from facility f " .
        " left join users u on f.id=u.facility_id " .
        " left join  billing b on b.provider_id=u.id and b.pid = ?  " .
        " where billing_location=1", [$stmt['pid']]);
    $row = sqlFetchArray($atres);
    $billing_contact = "{$row['attn']}";
    $billing_phone = "{$row['phone']}";

    // dunning message setup

    // insurance has paid something
    // $stmt['age'] how old is the invoice
    // $stmt['dun_count'] number of statements run
    // $stmt['level_closed'] <= 3 insurance 4 = patient

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        if ($stmt['ins_paid'] != 0 || $stmt['level_closed'] == 4) {
            // do collection messages
            switch ($stmt['age']) {
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('first_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('first_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('second_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('second_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('third_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('third_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('fourth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fourth_dun_msg_text');
                    break;
                case $stmt['age'] >= OEGlobalsBag::getInstance()->getInt('fifth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fifth_dun_msg_text');
                    break;
            }
        }
    }

    // Text only labels

    $label_addressee = xl('ADDRESSED TO');
    $label_remitto = xl('REMIT TO');
    $label_chartnum = xl('Chart Number');
    $label_insinfo = xl('Insurance information on file');
    $label_totaldue = xl('Total amount due');
    $label_payby = xl('If paying by');
    $label_cards = xl('VISA/MC/Discovery/HSA');
    $label_cardnum = xl('Card');
    $label_expiry = xl('Exp');
    $label_cvv = xl('CVV');
    $label_sign = xl('Signature');
    $label_retpay = xl('Return above part with your payment');
    $label_pgbrk = xl('STATEMENT SUMMARY');
    $label_visit = xl('Visit Date');
    $label_desc = xl('Description');
    $label_amt = xl('Amount');

    // This is the text for the top part of the page, up to but not
    // including the detail lines.  Some examples of variable fields are:
    //  %s    = string with no minimum width
    //  %9s   = right-justified string of 9 characters padded with spaces
    //  %-25s = left-justified string of 25 characters padded with spaces
    // Note that "\n" is a line feed (new line) character.
    // reformatted to handle i8n by tony
    $providerNAME = getProviderName($stmt['provider_id']);
    if ($windowed) {
        $toLines = [];
        foreach ([0, 1, 2, 3] as $i) {
            $ln = StatementEnvelope::stmtToLine($stmt, $i);
            if ($ln !== '') {
                $toLines[] = $ln;
            }
        }
        if (!$env->recipientFits($toLines)) {
            throw new \OpenEMR\Billing\Statement\StatementAddressException('The address does not fit the envelope window');
        }
        $block = $env->textAddressBlock($remit_name, $remit_addr, $remit_csz, $toLines);
        $bodyColumns = StatementEnvelope::textBodyColumns();
        $bodyIndent = StatementEnvelope::textBodyIndent();
        $out = $block['text'];
        $clinicNameLine = sprintf("%-30s %s %-s", $clinic_name, StatementEnvelope::stmtString($stmt, 'patient'), StatementEnvelope::stmtString($stmt, 'today'));
        $providerLine = sprintf("%-30s %s: %-s", $providerNAME, $label_chartnum, StatementEnvelope::stmtString($stmt, 'pid'));
        $clinicAddrLine = sprintf("%-30s %s", $clinic_addr, $label_insinfo);
        $out .= StatementEnvelope::formatTextBodyLine($clinicNameLine, $bodyColumns, $bodyIndent) . "\n";
        $out .= StatementEnvelope::formatTextBodyLine($providerLine, $bodyColumns, $bodyIndent) . "\n";
        $out .= StatementEnvelope::formatTextBodyLine($clinicAddrLine, $bodyColumns, $bodyIndent) . "\n";
        $cszLine = sprintf("%-30s %-s: %-s", $clinic_csz, $label_totaldue, StatementEnvelope::stmtString($stmt, 'amount'));
        $out .= StatementEnvelope::formatTextBodyLine($cszLine, $bodyColumns, $bodyIndent) . "\n";
        $out .= "\n";
        // The city line is one of the five clinic lines. A wrap takes another row.
        $count = StatementEnvelope::textHeaderRows($block['lines'], $cszLine);
        $headerLines = [$clinicNameLine, $providerLine, $clinicAddrLine, ''];
    } else {
        $out = "\n\n";
        $out .= sprintf("%-30s %s %-s\n", $clinic_name, $stmt['patient'], $stmt['today']);
        $out .= sprintf("%-30s %s: %-s\n", $providerNAME, $label_chartnum, $stmt['pid']);
        $out .= sprintf("%-30s %s\n", $clinic_addr, $label_insinfo);
        $out .= sprintf("%-30s %-s: %-s\n", $clinic_csz, $label_totaldue, $stmt['amount']);
        $out .= "\n";
        $out .= sprintf("       %-30s %-s\n", $label_addressee, $label_remitto);
        $out .= sprintf("       %-30s %s\n", StatementEnvelope::stmtToLine($stmt, 0), $remit_name);
        $out .= sprintf("       %-30s %s\n", StatementEnvelope::stmtToLine($stmt, 1), StatementEnvelope::indentTextRemit($remit_addr));
        $out .= sprintf("       %-30s %s\n", StatementEnvelope::stmtToLine($stmt, 2), $remit_csz);
        $toLine3 = StatementEnvelope::stmtToLine($stmt, 3);
        if ($toLine3 !== '') {
            $out .= sprintf("   %-32s\n", $toLine3);
        }
        $count = 25;
    }

    $separatorLine = "_________________________________________________________________";
    $payLine = sprintf("%-32s", $label_payby . ' ' . $label_cards);
    $cardLine = sprintf(
        "%s_____________________  %s______ %s______ %s___________________",
        $label_cardnum,
        $label_expiry,
        $label_cvv,
        $label_sign
    );
    $dashLine = "-----------------------------------------------------------------";
    $returnLine = sprintf("%-20s %s", '', $label_retpay);
    $summaryLine = sprintf("_______________________ %s _______________________", $label_pgbrk);
    if ($windowed) {
        $chargeHeading = StatementEnvelope::textChargeHeading(
            $label_visit,
            $label_desc,
            $label_amt,
            $bodyColumns
        );
        $stubLines = [
            $separatorLine,
            '',
            $payLine,
            '',
            $cardLine,
            '',
            $dashLine,
            $returnLine,
            '',
            $summaryLine,
            '',
            $chargeHeading,
            '',
        ];
        foreach ($stubLines as $stubLine) {
            $out .= StatementEnvelope::formatTextBodyLine($stubLine, $bodyColumns, $bodyIndent) . "\n";
        }
        $headerLines = array_merge($headerLines, $stubLines);
        foreach ($headerLines as $headerLine) {
            $painted = count(StatementEnvelope::plainTextLines($headerLine, $bodyColumns));
            if ($painted > 1) {
                $count += $painted - 1;
            }
        }
    } else {
        $out .= $separatorLine . "\n";
        $out .= "\n";
        $out .= $payLine . "\n";
        $out .= "\n";
        $out .= $cardLine . "\n\n";
        $out .= $dashLine . "\n";
        $out .= $returnLine . "\n";
        $out .= "\n";
        $out .= $summaryLine . "\n";
        $out .= "\n";
        $out .= sprintf("%-11s %-46s %s\n", $label_visit, $label_desc, $label_amt);
        $out .= "\n";
    }

    // Aging covers every charge. Stopping at the page break must not drop a later one.
    //
    $num_ages = 4;
    $aging = [];
    for ($age_index = 0; $age_index < $num_ages; ++$age_index) {
        $aging[$age_index] = 0.00;
    }

    $todays_time = strtotime(date('Y-m-d'));
    $chargeLines = [];
    if (is_array($stmt)) {
        $linesValue = $stmt['lines'] ?? null;
        if (is_array($linesValue)) {
            $chargeLines = $linesValue;
        }
    }
    foreach ($chargeLines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $dosValue = $line['dos'] ?? '';
        $dos = is_scalar($dosValue) ? (string) $dosValue : '';
        $age_in_days = (int) (($todays_time - strtotime($dos)) / (60 * 60 * 24));
        $age_index = (int) (($age_in_days - 1) / 30);
        $age_index = max(0, min($num_ages - 1, $age_index));
        $chargeAmount = $line['amount'] ?? 0;
        $chargePaid = $line['paid'] ?? 0;
        $aging[$age_index] += (is_numeric($chargeAmount) ? (float) $chargeAmount : 0.0)
            - (is_numeric($chargePaid) ? (float) $chargePaid : 0.0);
    }

    $footer = "";
    # Generate the string of aging text.  This will look like:
    # Current xxx.xx / 31-60 x.xx / 61-90 x.xx / Over-90 xxx.xx
    # ....+....1....+....2....+....3....+....4....+....5....+....6....+
    #
    $ageline = xl('Current') . ' ' . sprintf("%.2f", $aging[0]);
    for ($age_index = 1; $age_index < ($num_ages - 1); ++$age_index) {
        $ageline .= ' / ' . ($age_index * 30 + 1) . '-' . ($age_index * 30 + 30) .
            sprintf(" %.2f", $aging[$age_index]);
    }

    // Fixed text labels
    $label_ptname = xl('Name');
    $label_today = xl('Date');
    $label_due = xl('Amount Due');
    $label_thanks = xl('Thank you for choosing');
    $label_call = xl('Please call if any of the above information is incorrect.');
    $label_prompt = xl('We appreciate prompt payment of balances due.');
    $label_dept = xl('Billing Department');
    $label_bill_phone = (!empty(OEGlobalsBag::getInstance()->getString('billing_phone_number')) ? OEGlobalsBag::getInstance()->getString('billing_phone_number') : $billing_phone );
    $label_appointments = xl('Future Appointments') . ':';

    // This is the bottom portion of the page.
    $billNote = "";
    $patientName = "";
    $statementToday = "";
    $amountDue = "";
    if (is_array($stmt)) {
        $noteValue = $stmt['bill_note'] ?? null;
        $billNote = is_scalar($noteValue) ? (string) $noteValue : "";
        $patientValue = $stmt['patient'] ?? null;
        $patientName = is_scalar($patientValue) ? (string) $patientValue : "";
        $todayValue = $stmt['today'] ?? null;
        $statementToday = is_scalar($todayValue) ? (string) $todayValue : "";
        $amountValue = $stmt['amount'] ?? null;
        $amountDue = is_scalar($amountValue) ? (string) $amountValue : "";
    }

    $footer .= "\n";
    if (strlen($billNote) != 0 && OEGlobalsBag::getInstance()->getBoolean('statement_bill_note_print')) {
        $footer .= sprintf("%-46s\n", $billNote);
    }

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        $footer .= sprintf("%-46s\n", $dun_message);
    }

    $footer .= "\n";
    $footer .= sprintf(
        "%-s: %-25s %-s: %-14s %-s: %8s\n",
        $label_ptname,
        $patientName,
        $label_today,
        oeFormatShortDate($statementToday),
        $label_due,
        $amountDue
    );
    $footer .= "__________________________________________________________________\n";
    $footer .= "\n";
    $footer .= sprintf("%-s\n", $label_call);
    $footer .= sprintf("%-s\n", $label_prompt);
    $footer .= "\n";
    $footer .= sprintf("%-s\n", $billing_contact);
    $footer .= sprintf("  %-s %-25s\n", $label_dept, $label_bill_phone);
    if (OEGlobalsBag::getInstance()->getBoolean('statement_message_to_patient')) {
        $footer .= "\n";
        $statement_message = OEGlobalsBag::getInstance()->getString('statement_msg_text');
        $footer .= sprintf("%-40s\n", $statement_message);
    }

    if (OEGlobalsBag::getInstance()->getBoolean('show_aging_on_custom_statement')) {
        # code for ageing
        $ageline .= ' / ' . xl('Over') . '-' . ($age_index * 30) .
            sprintf(" %.2f", $aging[$age_index]);
        $footer .= "\n" . $ageline . "\n\n";
    }

    if (OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement') != 0) {
        $footer .= "\n";
        $num_appts = OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement');
        $next_day = mktime(0, 0, 0, date('m'), date('d') + 1, date('Y'));
        # add one day to date so it will not get todays appointment
        $current_date2 = date('Y-m-d', $next_day);
        $events = fetchNextXAppts($current_date2, $stmt['pid'], $num_appts);
        $j = 0;
        $footer .= sprintf("%-s\n", $label_appointments);
        #loop to add the appointments
        for ($x = 1; $x <= $num_appts; $x++) {
            $next_appoint_date = oeFormatShortDate($events[$j]['pc_eventDate']);
            $next_appoint_time = substr((string) $events[$j]['pc_startTime'], 0, 5);
            if (strlen((string) $events[$j]['umname']) != 0) {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' . $events[$j]['umname'] .
                    ' ' .  $events[$j]['ulname'];
            } else {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' .  $events[$j]['ulname'];
            }

            if (strlen($next_appoint_time) != 0) {
                $label_plsnote[$j] = xlt('Date') . ': ' . text($next_appoint_date) . ' ' . xlt('Time') .
                    ' ' . text($next_appoint_time) . ' ' . xlt('Provider') . ' ' . text($next_appoint_provider);
                $footer .= sprintf("%-s\n", $label_plsnote[$j]);
            }

            $j++;
        }
    }

    // Letter stubs pad to line 42. A shorter sheet keeps the footer on page one.
    // An amount wider than the sheet wraps onto another row, and that row is reserved too.
    $padTo = 42;
    $pageLines = 0;
    $footerRows = 0;
    if ($windowed) {
        $pageLines = StatementEnvelope::textBodyPageLines();
        $pieces = explode("\n", $footer);
        if ($pieces[array_key_last($pieces)] === '') {
            array_pop($pieces);
        }
        $footerRows = 0;
        foreach ($pieces as $piece) {
            $footerRows += count(StatementEnvelope::plainTextLines($piece, $bodyColumns));
        }
        $footer = StatementEnvelope::formatTextBodyBlock($footer, $bodyColumns, $bodyIndent);
        $padTo = min(42, $pageLines - $footerRows);
        if ($padTo < 1) {
            $padTo = 1;
        }
    }
    // This generates the detail lines.  Again, note that the values must
    // be specified in the order used.
    //
    // Charges that do not fit this sheet continue on the next one.
    $windowedLines = [];
    foreach ($chargeLines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $descValue = $line['desc'] ?? '';
        $descText = is_scalar($descValue) ? (string) $descValue : '';
        $description = OEGlobalsBag::getInstance()->getBoolean('use_custom_statement') ? substr($descText, 0, 30) : $descText;

        $tmp = substr($description, 0, 14);
        if (in_array($tmp, ['Procedure 9920', 'Procedure 9921', 'Procedure 9200', 'Procedure 9201'], true)) {
            $description = str_replace("Procedure", xl('Office Visit') . ":", $description);
        }

        // 92002-14 are Eye Office Visit Codes

        $dosValue = $line['dos'] ?? '';
        $dos = is_scalar($dosValue) ? (string) $dosValue : '';
        $detail = $line['detail'] ?? null;
        if (!is_array($detail)) {
            $detail = [];
        }
        ksort($detail);
        foreach ($detail as $dkey => $ddata) {
            if (!is_array($ddata)) {
                continue;
            }
            $ddate = substr((string) $dkey, 0, 10);
            if (\Composer\Pcre\Preg::match('/^(\d\d\d\d)(\d\d)(\d\d)\s*$/', $ddate, $matches) === 1) {
                $year = $matches[1] ?? null;
                $month = $matches[2] ?? null;
                $day = $matches[3] ?? null;
                if (is_string($year) && is_string($month) && is_string($day)) {
                    $ddate = $year . '-' . $month . '-' . $day;
                }
            }

            $amount = '';
            $paymentRaw = $ddata['pmt'] ?? null;
            $reasonRaw = $ddata['rsn'] ?? null;
            $chargeRaw = $ddata['chg'] ?? null;
            $hasPayment = is_scalar($paymentRaw) && !in_array($paymentRaw, [false, 0, 0.0, '0', ''], true);
            $hasReason = is_scalar($reasonRaw) && !in_array($reasonRaw, [false, 0, 0.0, '0', ''], true);
            $hasCharge = is_scalar($chargeRaw) && !in_array($chargeRaw, [false, 0, 0.0, '0', ''], true);
            $payment = is_numeric($paymentRaw) ? (float) $paymentRaw : 0.0;
            $charge = is_numeric($chargeRaw) ? (float) $chargeRaw : 0.0;
            $reason = is_scalar($reasonRaw) ? (string) $reasonRaw : '';
            $source = is_scalar($ddata['src'] ?? null) ? (string) $ddata['src'] : '';
            $method = is_scalar($ddata['pmt_method'] ?? null) ? (string) $ddata['pmt_method'] : '';
            $payer = is_scalar($ddata['insurance_company'] ?? null) ? (string) $ddata['insurance_company'] : '';

            if ($hasPayment) {
                $amount = sprintf("%.2f", 0 - $payment);
                $desc = xl('Paid') . ' ' . oeFormatShortDate($ddate) . ': ' . $source . ' ' . $method . ' ' . $payer;
            } elseif ($hasReason) {
                if ($hasCharge) {
                    $amount = sprintf("%.2f", $charge);
                    $desc = xl('Adj') . ' ' .  oeFormatShortDate($ddate) . ': ' . $reason . ' ' . $method . ' ' . $payer;
                } else {
                    $desc = xl('Note') . ' ' . oeFormatShortDate($ddate) . ': ' . $reason . ' ' . $method . ' ' . $payer;
                }
            } elseif ($charge < 0) {
                $amount = sprintf("%.2f", $charge);
                $desc = xl('Patient Payment');
            } else {
                $amount = sprintf("%.2f", $charge);
                $desc = $description;
            }

            $descWidth = 45;
            if ($windowed) {
                $visitDate = oeFormatShortDate($dos);
                $windowedLines[] = StatementEnvelope::textDetailLine(
                    is_string($visitDate) ? $visitDate : '',
                    $desc,
                    $amount,
                    $bodyColumns
                ) . "\n";
            } else {
                $out .= sprintf("%-10s  %-" . $descWidth . "s%8s\n", oeFormatShortDate($dos), $desc, $amount);
                ++$count;
            }
            $dos = '';
        }
    }
    if ($windowed) {
        $rowCounts = [];
        $indentedLines = [];
        foreach ($windowedLines as $windowedLine) {
            $detailRows = 0;
            $detailText = rtrim($windowedLine, "\r\n");
            foreach (\Composer\Pcre\Preg::split("/\r\n|\n|\r/", $detailText) as $detailPart) {
                $detailRows += count(StatementEnvelope::plainTextLines($detailPart, $bodyColumns));
            }
            $rowCounts[] = max(1, $detailRows);
            $indentedLines[] = StatementEnvelope::formatTextBodyBlock($windowedLine, $bodyColumns, $bodyIndent);
        }
        $heading = StatementEnvelope::textChargeHeading(
            $label_visit,
            $label_desc,
            $label_amt,
            $bodyColumns
        );
        $out = StatementEnvelope::windowedDetail(
            $out,
            $count,
            $indentedLines,
            $rowCounts,
            $padTo,
            $pageLines,
            $footerRows,
            $footer,
            $heading,
            xl('Continued'),
            $bodyColumns,
            $bodyIndent,
            StatementEnvelope::TEXT_BODY_MARGIN_LINES
        );
    } else {
        while ($count < $padTo) {
            $out .= "\n";
            ++$count;
        }
        $out .= $footer;
    }
    $out .= "\014"; // this is a form feed

    return $out;
}


/**
 * Portal HTML statement. Read on screen, so it keeps the stock layout
 * even when printed statements are fitted to an envelope.
 */
function osp_create_HTML_statement($stmt)
{
    if (! $stmt['pid']) {
        return ""; // get out if no data
    }

    # minimum_amount_due_to _print
    if ($stmt['amount'] <= (OEGlobalsBag::getInstance()->get('minimum_amount_to_print')) && OEGlobalsBag::getInstance()->getBoolean('use_statement_print_exclusion')) {
        return "";
    }

    // First service-location facility, same source the stock portal statement uses.
    $row = QueryUtils::querySingleRow(
        <<<'SQL'
        SELECT
            f.name,
            f.street,
            f.city,
            f.state,
            f.postal_code,
            f.attn,
            f.phone
        FROM facility AS f
        LEFT JOIN users AS u
            ON f.id = u.facility_id
        LEFT JOIN billing AS b
            ON
                b.provider_id = u.id
                AND b.pid = ?
        WHERE f.service_location = 1
        SQL,
        [$stmt['pid']]
    );
    $clinic_name = StatementEnvelope::stmtString($row, 'name');
    $clinic_addr = StatementEnvelope::stmtString($row, 'street');
    $clinic_csz = StatementEnvelope::stmtString($row, 'city')
        . ', ' . StatementEnvelope::stmtString($row, 'state')
        . ', ' . StatementEnvelope::stmtString($row, 'postal_code');
    $billing_contact = StatementEnvelope::stmtString($row, 'attn');
    $billing_phone = StatementEnvelope::stmtString($row, 'phone');
    $remit_name = $clinic_name;
    $remit_addr = $clinic_addr;
    $remit_csz = $clinic_csz;

    ob_start();
    $find_provider = sqlQuery("SELECT * FROM form_encounter " .
        "WHERE pid = ? AND encounter = ? " .
        "ORDER BY id DESC LIMIT 1", [$stmt['pid'],$stmt['encounter']]);
    $providerID = $find_provider['provider_id'] ?? '';
    ?>
    <div style="padding-left:25px;">
    <?php
    echo report_header_2($stmt, $providerID);

    // dunning message setup

    // insurance has paid something
    // $stmt['age'] how old is the invoice
    // $stmt['dun_count'] number of statements run
    // $stmt['level_closed'] <= 3 insurance 4 = patient

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        if ($stmt['ins_paid'] != 0 || $stmt['level_closed'] == 4) {
            // do collection messages
            switch ($stmt['age']) {
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('first_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('first_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('second_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('second_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('third_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('third_dun_msg_text');
                    break;
                case $stmt['age'] <= OEGlobalsBag::getInstance()->getInt('fourth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fourth_dun_msg_text');
                    break;
                case $stmt['age'] >= OEGlobalsBag::getInstance()->getInt('fifth_dun_msg_set'):
                    $dun_message = OEGlobalsBag::getInstance()->getString('fifth_dun_msg_text');
                    break;
            }
        }
    }

    // Text only labels

    $label_addressee = xl('ADDRESSED TO');
    $label_remitto = xl('REMIT TO');
    $label_chartnum = xl('Chart Number');
    $label_insinfo = xl('Insurance information on file');
    $label_totaldue = xl('Total amount due');
    $label_payby = xl('If paying by');
    $label_cards = xl('VISA/MC/Discovery/HSA');
    $label_cardnum = xl('Card');
    $label_expiry = xl('Exp');
    $label_sign = xl('Signature');
    $label_retpay = xl('Please fill in credit information and send for review.');
    $label_pgbrk = xl('STATEMENT SUMMARY');
    $label_visit = xl('Visit Date');
    $label_desc = xl('Description');
    $label_amt = xl('Amount');

    // This is the text for the top part of the page, up to but not
    // including the detail lines.  Some examples of variable fields are:
    //  %s    = string with no minimum width
    //  %9s   = right-justified string of 9 characters padded with spaces
    //  %-25s = left-justified string of 25 characters padded with spaces
    // Note that "\n" is a line feed (new line) character.
    // reformatted to handle i8n by tony

    $out  = "<div style='margin-left:60px;margin-top:0px;'>";
    $out .= "\n";
    $out .= sprintf("_______________________ %s _______________________\n", $label_pgbrk);
    $out .= "\n";
    $out .= sprintf("%-11s %-46s %s\n", $label_visit, $label_desc, $label_amt);
    $out .= "\n";

    // This must be set to the number of lines generated above.
    //
    $count = 6;
    $num_ages = 4;
    $aging = [];
    for ($age_index = 0; $age_index < $num_ages; ++$age_index) {
        $aging[$age_index] = 0.00;
    }

    $todays_time = strtotime(date('Y-m-d'));

    // This generates the detail lines.  Again, note that the values must be specified in the order used.
    $chargeLines = [];
    if (is_array($stmt)) {
        $linesValue = $stmt['lines'] ?? null;
        if (is_array($linesValue)) {
            $chargeLines = $linesValue;
        }
    }
    foreach ($chargeLines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $descValue = $line['desc'] ?? '';
        $descText = is_scalar($descValue) ? (string) $descValue : '';
        $description = OEGlobalsBag::getInstance()->getBoolean('use_custom_statement') ? substr($descText, 0, 30) : $descText;

        $tmp = substr($description, 0, 14);
        if (in_array($tmp, ['Procedure 9920', 'Procedure 9921', 'Procedure 9200', 'Procedure 9201'], true)) {
            $description = str_replace("Procedure", xl('Office Visit') . ":", $description);
        }

        // 92002-14 are Eye Office Visit Codes

        $dosValue = $line['dos'] ?? '';
        $dos = is_scalar($dosValue) ? (string) $dosValue : '';
        $detail = $line['detail'] ?? null;
        if (!is_array($detail)) {
            $detail = [];
        }
        ksort($detail);
        # Compute the aging bucket index and accumulate into that bucket.
        $age_in_days = (int) (($todays_time - strtotime($dos)) / (60 * 60 * 24));
        $age_index = (int) (($age_in_days - 1) / 30);
        $age_index = max(0, min($num_ages - 1, $age_index));
        $chargeAmount = $line['amount'] ?? 0;
        $chargePaid = $line['paid'] ?? 0;
        $aging[$age_index] += (is_numeric($chargeAmount) ? (float) $chargeAmount : 0.0)
            - (is_numeric($chargePaid) ? (float) $chargePaid : 0.0);

        foreach ($detail as $dkey => $ddata) {
            if (!is_array($ddata)) {
                continue;
            }
            $ddate = substr((string) $dkey, 0, 10);
            if (preg_match('/^(\d\d\d\d)(\d\d)(\d\d)\s*$/', $ddate, $matches)) {
                $ddate = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
            }

            $amount = '';

            if ($ddata['pmt']) {
                $amount = sprintf("%.2f", 0 - $ddata['pmt']);
                $desc = xl('Paid') . ' ' . oeFormatShortDate($ddate) . ': ' . $ddata['src'] . ' ' . $ddata['pmt_method'] . ' ' . $ddata['insurance_company'];
            } elseif ($ddata['rsn']) {
                if ($ddata['chg']) {
                    $amount = sprintf("%.2f", $ddata['chg']);
                    $desc = xl('Adj') . ' ' .  oeFormatShortDate($ddate) . ': ' . $ddata['rsn'] . ' ' . $ddata['pmt_method'] . ' ' . $ddata['insurance_company'];
                } else {
                    $desc = xl('Note') . ' ' . oeFormatShortDate($ddate) . ': ' . $ddata['rsn'] . ' ' . $ddata['pmt_method'] . ' ' . $ddata['insurance_company'];
                }
            } elseif ($ddata['chg'] < 0) {
                $amount = sprintf("%.2f", $ddata['chg']);
                $desc = xl('Patient Payment');
            } else {
                $amount = sprintf("%.2f", $ddata['chg']);
                $desc = $description;
            }

            $out .= sprintf("%-10s  %-45s%8s\n", oeFormatShortDate($dos), $desc, $amount);
            $dos = '';
            ++$count;
        }
    }

    // This generates blank lines until we are at line 20.
    //  At line 20 we start middle third.

    // while ($count++ < 16) $out .= "\n";

    // Fixed text labels
    $label_ptname = xl('Name');
    $label_today = xl('Date');
    $label_due = xl('Due');
    $label_thanks = xl('Thank you for choosing');
    $label_call = xl('Please call or message if any of the above information is incorrect.');
    $label_prompt = xl('We appreciate prompt payment of balances due.');
    $label_dept = xl('Billing Department');
    $label_bill_phone = (!empty(OEGlobalsBag::getInstance()->getString('billing_phone_number')) ? OEGlobalsBag::getInstance()->getString('billing_phone_number') : $billing_phone );
    $label_appointments = xl('Future Appointments') . ':';

    // This is the top portion of the page.
    $out .= "\n";
    $billNote = $stmt['bill_note'] ?? '';
    $billNote = is_scalar($billNote) ? (string) $billNote : '';
    if (strlen($billNote) != 0 && OEGlobalsBag::getInstance()->getBoolean('statement_bill_note_print')) {
        $out .= sprintf("%-46s\n", $billNote);
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getBoolean('use_dunning_message')) {
        $out .= sprintf("%-46s\n", $dun_message);
        $count++;
    }

    $out .= "\n";
    $out .= sprintf(
        "%-s: %-25s %-s: %-14s %-s: %8s\n",
        $label_ptname,
        $stmt['patient'],
        $label_today,
        oeFormatShortDate($stmt['today']),
        $label_due,
        $stmt['amount']
    );
    $out .= "__________________________________________________________________\n";
    $out .= "\n";
    $out .= sprintf("%-s\n", $label_call);
    $out .= sprintf("%-s\n", $label_prompt);
    $out .= "\n";
    $out .= sprintf("%-s\n", $billing_contact);
    $out .= sprintf("  %-s %-25s\n", $label_dept, $label_bill_phone);
    if (OEGlobalsBag::getInstance()->getBoolean('statement_message_to_patient')) {
        $out .= "\n";
        $statement_message = OEGlobalsBag::getInstance()->getString('statement_msg_text');
        $out .= sprintf("%-40s\n", $statement_message);
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getBoolean('show_aging_on_custom_statement')) {
        # code for ageing
        $out .= "\n" . StatementAgingLine::format($aging) . "\n\n";
        $count++;
    }

    if (OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement') != 0) {
        $out .= "\n";
        $num_appts = OEGlobalsBag::getInstance()->getInt('number_appointments_on_statement');
        $next_day = mktime(0, 0, 0, date('m'), date('d') + 1, date('Y'));
        # add one day to date so it will not get todays appointment
        $current_date2 = date('Y-m-d', $next_day);
        $events = fetchNextXAppts($current_date2, $stmt['pid'], $num_appts);
        $j = 0;
        $out .= sprintf("%-s\n", $label_appointments);
        # loop to add the appointments
        for ($x = 1; $x <= $num_appts; $x++) {
            $next_appoint_date = oeFormatShortDate($events[$j]['pc_eventDate']);
            $next_appoint_time = substr((string) $events[$j]['pc_startTime'], 0, 5);
            if (strlen((string) $events[$j]['umname']) != 0) {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' . $events[$j]['umname'] . ' ' .  $events[$j]['ulname'];
            } else {
                $next_appoint_provider = $events[$j]['ufname'] . ' ' .  $events[$j]['ulname'];
            }

            if (strlen($next_appoint_time) != 0) {
                $label_plsnote[$j] = xlt('Date') . ': ' . text($next_appoint_date) . ' ' . xlt('Time') . ' ' . text($next_appoint_time) . ' ' . xlt('Provider') . ' ' . text($next_appoint_provider);
                $out .= sprintf("%-s\n", $label_plsnote[$j]);
            }

            $j++;
            $count++;
        }
    }

    $out .= sprintf("%-10s %s\n", null, $label_retpay);
    $out .= '</div>';
    $out .= '<div style="width:7.0in;border-top:1pt dotted black;font-size:12px;margin:0px;"><br /><br />
      <table style="width:8in;margin-left:20px;"><tr><td style="width:4.5in;"><br />
 ';
    $out .= $label_payby . ' ' . $label_cards;
    $out .= "<br /><br />";
    $out .= $label_cardnum . ': {TextInput}  ' . $label_expiry . ': {smTextInput} / {smTextInput} <br /><br />';
    $out .= $label_sign . '  {PatientSignature}<br />';
    $out .= "      </td><td style=width:2.0in;vertical-align:middle;'>";
    $practice_cards = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/visa_mc_disc_credit_card_logos_176x35.gif";
    if (file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/images/visa_mc_disc_credit_card_logos_176x35.gif")) {
        $amountDue = $stmt['amount'] ?? '';
        $amountDue = is_scalar($amountDue) ? (string) $amountDue : '';
        $out .= "<br /><p>" . $label_totaldue . ": " . text($amountDue) . "</p>";
    }

    $out .= "</td></tr></table>";

    $out .= '</div><br />';
    $to3 = StatementEnvelope::stmtToLine($stmt, 3);
    if ($to3 !== '') {
        $out .= sprintf("   %-32s\n", text($to3));
    }

    $out .= '<div style="width:8in;border-top:1pt solid black;"><br />';
    $out .= " <table width=\"100%\" style='width:6.0in;margin-left:40px;'><tr>";
    $out .= '<td style="width:3.0in;vertical-align:top;text-align:left;"><b>'
        . text($label_addressee) . '</b><br />'
        . text(StatementEnvelope::stmtToLine($stmt, 0)) . '<br />'
        . text(StatementEnvelope::stmtToLine($stmt, 1)) . '<br />'
        . text(StatementEnvelope::stmtToLine($stmt, 2)) . '
      </td>
      <td style="width:3.0in;vertical-align:top;text-align:right;"><b>'
        . text($label_remitto) . '</b><br />'
        . text($remit_name) . '<br />'
        . nl2br(text($remit_addr), false) . '<br />'
        . text($remit_csz) . '
      </td>
      </tr></table>';

    $out .= "      </div></div>";
    $out .= "\014
  <br /><br />"; // this is a form feed
    echo $out;
    return ob_get_clean();
}
