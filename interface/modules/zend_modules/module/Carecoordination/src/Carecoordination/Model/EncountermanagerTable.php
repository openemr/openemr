<?php

/**
 * interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/EncountermanagerTable.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Riju K P <rijukp@zhservices.com>
 * @copyright Copyright (c) 2014 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Carecoordination\Model;

use CouchDB;
use DOMDocument;
use Dompdf\Dompdf;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\DirectMessaging\ErrorConstants;
use OpenEMR\Common\Utils\XmlUtils;
use OpenEMR\Core\OEGlobalsBag;
use XSLTProcessor;

// TODO: we need to refactor all of this so it can go into a class for this functionality
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/ccr/transmitCCD.php');

class EncountermanagerTable
{
    public function getEncounters($data, $getCount = null)
    {
        $query_data = [];
        $query = "SELECT pd.fname, pd.lname, pd.mname, date(fe.date) as date, fe.pid, fe.encounter, pd.date AS 'patient_creation_date',
                        u.fname as doc_fname, u.mname as doc_mname, u.lname as doc_lname, (select count(encounter) from form_encounter where pid=fe.pid) as enc_count,
                        (SELECT DATE(date) FROM form_encounter WHERE pid=fe.pid ORDER BY date DESC LIMIT 1) as last_visit_date,
						(select count(*) from ccda where pid=fe.pid and transfer=1) as ccda_transfer_count,
						(select count(*) from ccda where pid=fe.pid and transfer=1 and status=1) as ccda_successfull_transfer_count
                        FROM form_encounter AS fe
                        JOIN patient_data AS pd ON pd.pid=fe.pid
                        LEFT JOIN users AS u ON u.id=fe.provider_id ";
        if ($data['status']) {
            $query .= " LEFT JOIN combination_form AS cf ON cf.encounter = fe.encounter ";
        }

        $query .= " WHERE 1=1 ";

        if ($data['status'] == "signed") {
            $query .= " AND cf.encounter IS NOT NULL AND cf.encounter !=''";
        }

        if ($data['status'] == "unsigned") {
            $query .= " AND (cf.encounter IS  NULL OR cf.encounter ='')";
        }
        if ($data['from_date'] && $data['to_date']) {
            if ($data['search_type_date'] == 'date_patient_creation') {
                $query .= " AND pd.date BETWEEN ? AND ? ";
            } else {
                // default is encounter date
                $query .= " AND fe.date BETWEEN ? AND ? ";
            }
            $query_data[] = $data['from_date'];
            $query_data[] = $data['to_date'];
        }
        if (!empty($data['provider_id'])) {
            $query .= " AND (`fe`.`provider_id` = ? OR `fe`.`supervisor_id` = ?) ";
            $query_data[] = $data['provider_id'];
            $query_data[] = $data['provider_id'];
        }

        if (!empty($data['billing_facility_id'])) {
            $query .= " AND `fe`.`billing_facility` = ? ";
            $query_data[] = $data['billing_facility_id'];
        }

        if ($data['pid']) {
            $query .= " AND (fe.pid = ? OR pd.fname like ? OR pd.mname like ? OR pd.lname like ? OR CONCAT_WS(' ',pd.fname,pd.lname) like ?) ";
            $query_data[] = $data['pid'];
            $query_data[] = "%" . $data['pid'] . "%";
            $query_data[] = "%" . $data['pid'] . "%";
            $query_data[] = "%" . $data['pid'] . "%";
            $query_data[] = "%" . $data['pid'] . "%";
        }

        if ($data['encounter']) {
            $query .= " AND fe.encounter = ? ";
            $query_data[] = $data['encounter'];
        }

        $query .= " GROUP BY fe.pid ";

        $query .= " ORDER BY fe.pid, fe.date ";

        if ($getCount) {
            $res = QueryUtils::fetchRecords($query, $query_data);
            return count($res);
        }

        $query .= " LIMIT ? OFFSET ?";
        $resultLimit = is_array($data) ? ($data['results'] ?? null) : null;
        $resultOffset = is_array($data) ? ($data['limit_start'] ?? null) : null;
        $query_data[] = is_numeric($resultLimit) ? (int) $resultLimit : 0;
        $query_data[] = is_numeric($resultOffset) ? (int) $resultOffset : 0;
        return QueryUtils::fetchRecords($query, $query_data);
    }

    public function getStatus($data)
    {
        $pid = '';
        foreach ($data as $row) {
            if (!empty($pid)) {
                $pid .= ',';
            }

            $pid .= ($row['pid'] ?? '');
        }

        if (empty($pid)) {
            $pid = "''";
        }

        $query = "SELECT cc.*, DATE(fe.date) AS dos, CONCAT_WS(' ',u.fname, u.mname, u.lname) AS user_name FROM ccda AS cc
				LEFT JOIN form_encounter AS fe ON fe. pid = cc.pid AND fe.encounter = cc.encounter
				LEFT JOIN users AS u ON u.id = cc.user_id
				WHERE cc.pid in (?) ORDER BY cc.pid, cc.time desc";
        return QueryUtils::fetchRecords($query, [$pid]);
    }

    public function convert_to_yyyymmdd($date): string
    {
        $date = str_replace('/', '-', $date);
        $arr = explode('-', $date);
        $formatted_date = $arr[2] . "-" . $arr[0] . "-" . $arr[1];
        return $formatted_date;
    }

    /*
    * Convert date from database format to required format
    *
    * @param    String      $date       Date from database (format: YYYY-MM-DD)
    * @param    String      $format     Required date format
    *
    * @return   String      $formatted_date New formatted date
    */
    public function date_format($date, $format)
    {
        if (!$date) {
            return;
        }

        $format = $format ?: 'm/d/y';
        $temp = explode(' ', (string) $date); // split using space and consider the first portion, in case of date with time
        $date = $temp[0];
        $date = str_replace('/', '-', $date);
        $arr = explode('-', $date);

        $formatted_date = $date;
        if ($format == 'm/d/y') {
            $formatted_date = $arr[1] . "/" . $arr[2] . "/" . $arr[0];
        }

        $formatted_date = $temp[1] ? $formatted_date . " " . $temp[1] : $formatted_date; // append the time, if exists, with the new formatted date
        return $formatted_date;
    }

    public function getFile($id)
    {
        $query = "select couch_docid, couch_revid, ccda_data, encrypted from ccda where id=?";
        $result = QueryUtils::fetchRecords($query, [$id]);
        foreach ($result as $row) {
            if ($row['couch_docid'] != '') {
                $couch = new CouchDB();
                $resp = $couch->retrieve_doc($row['couch_docid']);
                $respData = is_object($resp) && property_exists($resp, 'data') ? $resp->data : null;
                if ($row['encrypted']) {
                    $cryptoGen = ServiceContainer::getCrypto();
                    $content = $cryptoGen->decryptFromFilesystem(is_string($respData) ? $respData : '');
                } else {
                    $content = base64_decode(is_string($respData) ? $respData : '');
                }
            } elseif (!$row['couch_docid']) {
                if (!filesize($row['ccda_data'])) {
                    continue;
                }
                $fccda = fopen($row['ccda_data'], "r");
                if ($row['encrypted']) {
                    $cryptoGen = ServiceContainer::getCrypto();
                    $content = $cryptoGen->decryptFromFilesystem(fread($fccda, filesize($row['ccda_data'])));
                } else {
                    $content = fread($fccda, filesize($row['ccda_data']));
                }
                fclose($fccda);
            } else {
                $content = $row['ccda_data'];
            }

            return $content;
        }
    }

    private function getCcdaAsPdf(string $ccda)
    {
        $dompdf = new Dompdf();
        $dompdf->loadHtml($this->getCcdaAsHTML($ccda));
        $dompdf->render();
        return $dompdf->output();
    }

    private function getCcdaAsXml(string $ccda): string
    {
        $xml = XmlUtils::loadString($ccda);
        $output = $xml->asXML();
        if ($output === false) {
            throw new \RuntimeException("Failed to serialize CCDA as XML");
        }
        return $output;
    }

    public function getCcdaAsHTML(string $ccda)
    {
        $xml = XmlUtils::loadString($ccda);
        $xsl = new DOMDocument();
        // cda.xsl is self contained with bootstrap and jquery.
        // cda-web.xsl is used when referencing styles from internet.
        $xsl->load(__DIR__ . '/../../../../../public/xsl/cda.xsl');
        $proc = new XSLTProcessor();
        if (!$proc->importStyleSheet($xsl)) { // attach the xsl rules
            throw new \RuntimeException("CDA Stylesheet could not be found");
        }
        $outputFile = sys_get_temp_dir() . '/out_' . time() . '.html';
        $proc->transformToURI($xml, $outputFile);

        return file_get_contents($outputFile);
    }

    /*
     * Connect to a phiMail Direct Messaging server and transmit
     * a CCDA document to the specified recipient. If the message is accepted by the
     * server, the script will return "SUCCESS", otherwise it will return an error msg.
     * @param DOMDocument ccd the xml data to transmit, a CCDA document is assumed
     * @param string recipient the Direct Address of the recipient
     * @param string requested_by user | patient
     * @return string result of operation
     */
    public function transmitCcdToRecipients($data = []): string
    {
        $ccda_combination = $data['ccda_combination'];
        $recipients = $data['recipients'];
        $xml_type = strtolower($data['xml_type'] ?? '');
        $rec_arr = explode(";", (string) $recipients);
        $d_Address = '';
        // no point in continuing if we are not setup here
        $config_err = xl(ErrorConstants::MESSAGING_DISABLED) . " " . ErrorConstants::ERROR_CODE_ABBREVIATION . ":";
        if (!OEGlobalsBag::getInstance()->getBoolean('phimail_enable')) {
            return ("$config_err " . ErrorConstants::ERROR_CODE_MESSAGING_DISABLED);
        }

        $verifyMessageReceivedChecked = OEGlobalsBag::getInstance()->getBoolean('phimail_verifyrecipientreceived_enable');

        $elec_sent = [];
        try {
            foreach ($rec_arr as $recipient) {
                $elec_sent = [];
                $arr = explode('|', (string) $ccda_combination);
                foreach ($arr as $value) {
                    $query = "SELECT id,transaction_id,transaction_chosen FROM  ccda WHERE pid = ? ORDER BY id DESC LIMIT 1";
                    $result = QueryUtils::fetchRecords($query, [$value]);
                    $ccda_id = null;
                    $trans_id = null;
                    $trans_chosen = false;
                    // weird foreach loop considering the limit 1 up above?
                    foreach ($result as $val) {
                        $ccda_id = $val['id'];
                        // gets connected at the time the ccda is created
                        $trans_id = $val['transaction_id'];
                        $trans_chosen = in_array($val['transaction_chosen'] ?? null, [1, '1'], true);
                    }

                    $elec_sent[] = ['pid' => $value, 'map_id' => $trans_id];

                    $documents = \Document::getDocumentsForForeignReferenceId('ccda', $ccda_id);
                    if (empty($documents[0])) {
                        throw new \RuntimeException("Cannot send document as document was not generated for ccda with ccda id " . $ccda_id);
                    }
                    $document = $documents[0];
                    $ccda = $document->get_data();
                    // use the filename that exists in the document for what is sent
                    $fileName = (string) $document->get_name();
                    $ccdaString = (string) $ccda;
                    if ($ccdaString === '' || $fileName === '') {
                        throw new \RuntimeException("Cannot send document as document data was empty or filename was empty for document with id "
                            . $document->get_id());
                    }

                    $ccda_file = match ($xml_type) {
                        'html' => $this->getCcdaAsHTML($ccdaString),
                        'pdf' => $this->getCcdaAsPdf($ccdaString),
                        'xml' => $this->getCcdaAsXml($ccdaString),
                        default => throw new \RuntimeException("Unsupported CCDA export type: " . $xml_type),
                    };
                    $replaceExt = "." . $xml_type;
                    $extpos = strrpos($fileName, ".xml");
                    if ($extpos !== false) {
                        $fileName = substr_replace($fileName, $replaceExt, $extpos, strlen($replaceExt));
                    }

                    // there is no way currently to specify this came from the patient so we force to clinician.
                    // Default xml type is CCD  (ie Continuity of Care Document)
                    // The referral staff chose the C-CDA for, so a reply to it can be filed with that referral. The
                    // most recent referral, linked when they chose none, is a guess, and a reply isn't filed by it.
                    $referralId = $trans_chosen && is_numeric($trans_id) ? (int)$trans_id : null;
                    $result = transmitCCD($value, $ccda_file, $recipient, 'clinician', "CCD", $xml_type, '', $fileName, $verifyMessageReceivedChecked, $referralId);
                    if ($result !== "SUCCESS") {
                        $d_Address .= ' ' . $recipient . "(" . $result . ")";
                    }
                }
            }
        } catch (\Throwable $exception) {
            ServiceContainer::getLogger()->error("EncountermanagerTable: " . $exception->getMessage(), ['data' => $data, 'exception' => $exception]);
            return ("Delivery failed to send");
        }

        if ($d_Address == '') {
            foreach ($elec_sent as $elec) {
                // check to make sure its a valid ccda
                $collect = amcCollect('send_sum_valid_ccda', $elec['pid'], 'transactions', $elec['map_id']);
                // if the ccda is invalid we are not going to mark this as complete at all.
                if (!empty($collect)) {
                    amcAdd('send_sum_amc', true, $elec['pid'], 'transactions', $elec['map_id']);
                    amcAdd('send_sum_elec_amc', true, $elec['pid'], 'transactions', $elec['map_id']);
                    // when we use EMR Direct it ensures deliverability to the recipient so we automatically mark the ccda summary of care as confirmed
                    amcAdd('send_sum_elec_amc_confirmed', true, $elec['pid'], 'transactions', $elec['map_id']);
                }
            }

            return ("Successfully Sent");
        } else {
            return ("Delivery failed to send or was not allowed to:" . $d_Address);
        }
    }

    public function getFileID($pid, $limit = 1)
    {
        $query = "SELECT cc.id, pd.fname, pd.lname, pd.pid FROM ccda AS cc
		    LEFT JOIN patient_data AS pd ON pd.pid=cc.pid
		    WHERE cc.pid = ?
		    ORDER BY cc.id DESC LIMIT ?";
        return QueryUtils::fetchRecords($query, [$pid, is_numeric($limit) ? (int) $limit : 1]);
    }

    /*
    * Save new user with abook type emr_direct
    *
    * @param    String      first name
    * @param    String      last name
    * @param    String      direct address
    *
    */
    public function AddNewUSer($data = [])
    {
        $fname = $data['fname'];
        $lname = $data['lname'];
        $direct_address = $data['direct_address'];
        $query = "INSERT INTO users SET username = ? ,password = ? ,authorized = ?,fname = ?,lname = ?,email = ?,active = ?,abook_type = ?";
        QueryUtils::sqlStatementThrowException($query, ['', '', 0, $fname, $lname, $direct_address, 1, 'emr_direct']);
    }
}
