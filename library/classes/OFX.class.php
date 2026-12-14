<?php

/**
 * Generate OFX statements from billing records.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR contributors
 * @copyright Copyright (c) OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/config.php";

/**
 * class OFX
 *
 */
class OFX
{
    public $config;
    /**
     * Constructor sets all OFX attributes to their default value
     */
    public function __construct(public $billing_array = [])
    {
        $this->config = OEGlobalsBag::getInstance()->get('oer_config')['ofx'];
    }

    public function get_OFX(): string
    {
        if (!is_array($this->billing_array) || $this->billing_array === []) {
            throw new \UnexpectedValueException("Cannot generate OFX without billing records.");
        }

        $date_start = null;
        $date_end = null;
        $trns = [];
        $sum = 0.00;
        foreach ($this->billing_array as $bill) {
            if (!is_array($bill)) {
                throw new \UnexpectedValueException("Cannot generate OFX with an invalid billing record.");
            }
            if ($bill['code_type'] != "ICD9" && $bill['code_type'] != "COPAY") {
                $key = $bill['pid'] . "-" . $bill['encounter'];
                $formattedDate = $this->formatBillDate($bill['bill_date'] ?? null);
                if (!is_numeric($bill['fee'] ?? null)) {
                    throw new \UnexpectedValueException("Cannot generate OFX with an invalid billing amount.");
                }
                if (!isset($trns[$key])) {
                    $trns[$key] = ['amount' => 0.00, 'date' => '', 'memo' => '', 'payeeid' => '', 'name' => ''];
                }
                $trns[$key]['amount'] += $bill['fee'];
                $trns[$key]['date'] = $formattedDate;
                $trns[$key]['memo'] .= $bill['code'] . " ";
                $trns[$key]['payeeid'] = $bill['pid'];
                $trns[$key]['name'] = $bill['name'];
                if ($date_start === null || $date_start > $formattedDate) {
                    $date_start = $formattedDate;
                }

                if ($date_end === null || $date_end < $formattedDate) {
                    $date_end = $formattedDate;
                }
            }
        }

        if ($date_start === null || $date_end === null) {
            throw new \UnexpectedValueException("Cannot generate OFX without billable records.");
        }

        $string = $this->_ofx_header() . "\n";
        $string .= "<DTSTART>" . $date_start . "\n";
        $string .= "<DTEND>" . $date_end . "\n";

        foreach ($trns as $key => $trn) {
            $string .= "<STMTTRN>\n";
            $string .= "<TRNTYPE>CREDIT\n";
            $string .= "<DTPOSTED>" . $trn['date'] . "\n";
            $string .= "<TRNAMT>" . sprintf("%0.2f", $trn['amount']) . "\n";
            $string .= "<FITID>" . $key . "\n";
            $string .= "<NAME>" . $trn['name'] . "\n";
            $string .= "<CHECKNUM>" . $key . "\n";
            $string .= "<PAYEEID>" . $trn['payeeid'] . "\n";
            $string .= "<MEMO>" . trim($trn['memo']) . "\n";
            $string .= "</STMTTRN>\n";
            $sum += $trn['amount'];
        }

        $string .= $this->_ofx_footer($sum);
        return $string;
    }

    private function formatBillDate(mixed $billDate): string
    {
        if (!is_string($billDate) || str_contains($billDate, "\0") || ($timestamp = strtotime($billDate)) === false) {
            throw new \UnexpectedValueException("Cannot generate OFX with an invalid bill date.");
        }

        return date("YmdHis", $timestamp);
    }

    public function _ofx_header(): string
    {
        $string = "OFXHEADER:100\n";
        $string .= "DATA:OFXSGML\n";
        $string .= "VERSION:102\n";
        $string .= "SECURITY:NONE\n";
        $string .= "ENCODING:USASCII\n";
        $string .= "CHARSET:1252\n";
        $string .= "COMPRESSION:NONE\n";
        $string .= "OLDFILEUID:NONE\n";
        $string .= "NEWFILEUID:NONE\n\n";
        $string .= "<OFX>\n";
        $string .= "<SIGNONMSGSRSV1>\n";
        $string .= "<SONRS>\n";
        $string .= "<STATUS>\n";
        $string .= "<CODE>0\n";
        $string .= "<SEVERITY>INFO\n";
        $string .= "</STATUS>\n";
        $string .= "<DTSERVER>" . date("YmdHis") . "\n";
        $string .= "<LANGUAGE>ENG\n";

        //OpenEMR doesn't have a good grasp of timezone so we will need to revisit this later if it causes problems for transaction timestamping
        $string .= "<DTACCTUP>" . date("YmdHis") . ".000[-8:PST]\n";

        //intuit programs requires the fields below or it won't accept our ofx transactions
        $string .= "<FI>\n";
        $string .= "<ORG>Bank of America\n";
        $string .= "<FID>5959\n";
        $string .= "</FI>\n";
        $string .= "<INTU.BID>6526\n";
        $string .= "<INTU.USERID>111111111\n";
        //end intuit specific fields

        $string .= "</SONRS>\n";
        $string .= "</SIGNONMSGSRSV1>\n";

        $string .= "<BANKMSGSRSV1>\n";
        $string .= "<STMTTRNRS>\n";
        $string .= "<TRNUID>0\n";
        $string .= "<STATUS>\n";
        $string .= "<CODE>0\n";
        $string .= "<SEVERITY>INFO\n";
        $string .= "</STATUS>\n";
        $string .= "<STMTRS>\n";
        $string .= "<CURDEF>USD\n";
        $string .= "<BANKACCTFROM>\n";
        $string .= "<BANKID>" . $this->config['bankid'] . "\n";
        $string .= "<ACCTID>" . $this->config['acctid'] . "\n";
        $string .= "<ACCTTYPE>CHECKING";
        $string .= "</BANKACCTFROM>\n";
        $string .= "<BANKTRANLIST>\n";
        return $string;
    }

    public function _ofx_footer($sum): string
    {
        $string = "</BANKTRANLIST>\n";
        $string .= "<LEDGERBAL>\n";
        $string .= "<BALAMT>" . sprintf("%0.2f", $sum) . "\n";
        $string .= "<DTASOF>" . date("YmdHis") . "\n";
        $string .= "</LEDGERBAL>\n";
        $string .= "</STMTRS>\n";
        $string .= "</STMTTRNRS>\n";
        $string .= "</BANKMSGSRSV1>\n";
        $string .= "</OFX>\n";
        return $string;
    }
}
